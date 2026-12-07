<?php

namespace App\Services;

use App\Enums\Role;
use App\Models\Attendance;
use App\Models\Classroom;
use App\Models\Schedule;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Rekap absensi per kelas untuk satu bulan atau satu semester (rapor, laporan dinas, administrasi BOS).
 *
 * - Hari efektif = hari sekolah (pengaturan sekolah) dalam periode, hanya sampai hari ini.
 * - Siswa = anggota aktif kelas saat ini + siswa yang punya catatan presensi di kelas ini pada periode itu
 *   (pindah kelas / keluar di tengah periode tetap tercatat, dengan keterangan).
 * - Hanya catatan dengan classroom_id kelas ini yang dihitung (catatan di kelas lama tidak ikut).
 */
class AttendanceRecap
{
    public const STATUSES = ['H', 'S', 'I', 'A'];

    /** Admin; guru yang menjadi wali kelas atau mengajar kelas ini (Jadwal). */
    public static function canView(User $u, Classroom $c): bool
    {
        if ($u->role === Role::Admin) {
            return true;
        }
        $tid = $u->teacher?->id;
        if ($u->role !== Role::Teacher || ! $tid) {
            return false;
        }

        return (int) $c->homeroom_teacher_id === $tid
            || Schedule::query()->where('classroom_id', $c->id)->where('teacher_id', $tid)->exists();
    }

    /**
     * Periode dari parameter: ?bulan=2026-11  atau  ?semester=ganjil|genap&tahun=2026/2027.
     *
     * @return array{kind:string, from:CarbonImmutable, to:CarbonImmutable, label:string, key:string}
     */
    public static function period(School $school, array $q): array
    {
        $tz = $school->timezone ?: config('tenancy.default_timezone');

        if (! empty($q['semester'])) {
            $sem = (string) $q['semester'];
            $year = (string) ($q['tahun'] ?? $school->currentAcademicYear());
            if (! in_array($sem, ['ganjil', 'genap'], true) || ! preg_match('/^(\d{4})\/(\d{4})$/', $year, $m) || (int) $m[2] !== (int) $m[1] + 1) {
                throw ValidationException::withMessages(['semester' => 'Pilih semester ganjil/genap dan tahun ajaran seperti 2026/2027.']);
            }
            $start = (int) $m[1];
            [$from, $to] = $sem === 'ganjil'
                ? [CarbonImmutable::create($start, 7, 1, 0, 0, 0, $tz), CarbonImmutable::create($start, 12, 31, 0, 0, 0, $tz)]
                : [CarbonImmutable::create($start + 1, 1, 1, 0, 0, 0, $tz), CarbonImmutable::create($start + 1, 6, 30, 0, 0, 0, $tz)];

            return ['kind' => 'semester', 'from' => $from, 'to' => $to, 'key' => $sem.'-'.$year,
                'label' => 'Semester '.ucfirst($sem).' '.$year.' ('.$from->translatedFormat('F').'–'.$to->translatedFormat('F Y').')'];
        }

        $month = (string) ($q['bulan'] ?? $school->localNow()->format('Y-m'));
        if (! preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $month, $m)) {
            throw ValidationException::withMessages(['bulan' => 'Bulan tidak valid (contoh: 2026-11).']);
        }
        $from = CarbonImmutable::create((int) $m[1], (int) $m[2], 1, 0, 0, 0, $tz);

        return ['kind' => 'bulan', 'from' => $from, 'to' => $from->endOfMonth()->startOfDay(), 'key' => $month, 'label' => $from->translatedFormat('F Y')];
    }

    /**
     * @param  array{kind:string, from:CarbonImmutable, to:CarbonImmutable, label:string}  $period
     */
    public function build(School $school, Classroom $c, array $period): array
    {
        [$from, $to] = [$period['from'], $period['to']];
        $today = $school->localNow()->startOfDay();
        $until = $to->lessThan($today) ? $to : $today;

        $records = Attendance::query()->where('classroom_id', $c->id)
            ->where('date', '>=', $from->toDateString())->where('date', '<=', $to->toDateString())
            ->get(['student_id', 'date', 'status', 'is_late']);
        $byStudent = $records->groupBy('student_id');

        // Hari efektif dihitung sejak catatan presensi pertama kelas ini di periode tersebut: sekolah yang baru
        // memakai aplikasi di tengah semester tidak ikut "alpa" untuk bulan-bulan sebelumnya.
        $first = $records->min(fn ($a) => substr((string) $a->date, 0, 10));
        $start = $first ? CarbonImmutable::parse($first, $from->getTimezone())->startOfDay() : $from;

        // Semua tanggal periode (untuk kisi harian bulanan) & hari efektif (hari sekolah s.d. hari ini).
        $dates = [];
        $effective = 0;
        for ($d = $from; $d->lessThanOrEqualTo($to); $d = $d->addDay()) {
            $school_day = $school->isSchoolDay($d);
            $dates[] = ['date' => $d->toDateString(), 'day' => (int) $d->format('j'), 'dow' => $d->translatedFormat('D'), 'school_day' => $school_day];
            if ($school_day && $d->greaterThanOrEqualTo($start) && $d->lessThanOrEqualTo($until)) {
                $effective++;
            }
        }

        $students = Student::query()
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('classroom_id', $c->id)->where('is_active', true))
                ->orWhereIn('id', $byStudent->keys()->all()))
            ->orderBy('name')->get(['id', 'nis', 'name', 'classroom_id', 'is_active', 'status']);

        $totals = ['H' => 0, 'S' => 0, 'I' => 0, 'A' => 0, 'late' => 0];
        $rows = $students->values()->map(function (Student $s, int $i) use ($byStudent, $c, $effective, &$totals) {
            $count = array_fill_keys(self::STATUSES, 0);
            $late = 0;
            $days = [];
            foreach ($byStudent->get($s->id, collect()) as $a) {
                $st = $a->status instanceof \BackedEnum ? $a->status->value : (string) $a->status;
                if (! isset($count[$st])) {
                    continue;
                }
                $count[$st]++;
                $late += ($st === 'H' && $a->is_late) ? 1 : 0;
                $days[substr((string) $a->date, 0, 10)] = $st.($st === 'H' && $a->is_late ? 'T' : '');
            }
            foreach ($count as $k => $v) {
                $totals[$k] += $v;
            }
            $totals['late'] += $late;
            $note = match (true) {
                (int) $s->classroom_id !== $c->id => 'Pindah kelas',
                ! $s->is_active => Student::STATUSES[$s->status] ?? 'Nonaktif',
                default => '',
            };

            return [
                'no' => $i + 1,
                'student' => ['id' => $s->id, 'nis' => $s->nis, 'name' => $s->name],
                'days' => $days,
                ...$count,
                'late' => $late,
                // Persentase hadir terhadap hari efektif (dibatasi 100%: catatan di luar hari sekolah tidak menaikkan persentase).
                'percent' => $effective > 0 ? min(100.0, round($count['H'] / $effective * 100, 1)) : null,
                'note' => $note,
            ];
        })->all();

        return [
            'school' => ['name' => $school->name],
            'classroom' => ['id' => $c->id, 'name' => $c->name, 'homeroom' => $c->homeroomTeacher?->name],
            'period' => ['kind' => $period['kind'], 'label' => $period['label'], 'from' => $from->toDateString(), 'to' => $to->toDateString(), 'key' => $period['key'] ?? ''],
            'effective_days' => $effective,
            'counted_from' => $start->toDateString(),
            'counted_until' => $until->toDateString(),
            'dates' => $period['kind'] === 'bulan' ? $dates : [],
            'rows' => $rows,
            'totals' => $totals,
            'generated_at' => $school->localNow()->translatedFormat('j F Y H:i'),
        ];
    }

    /**
     * Pilihan periode siap pakai (query string => label): 12 bulan terakhir, lalu semester tahun ajaran
     * berjalan & sebelumnya. Dipakai portal admin sebagai daftar putih (nilai dari pengguna tidak masuk URL mentah).
     */
    public static function choices(School $school): array
    {
        $out = [];
        $now = $school->localNow()->startOfMonth();
        for ($i = 0; $i < 12; $i++) {
            $d = $now->subMonths($i);
            $out['bulan='.$d->format('Y-m')] = $d->translatedFormat('F Y');
        }
        $start = (int) substr($school->currentAcademicYear(), 0, 4);
        foreach ([$start, $start - 1] as $y) {
            $tahun = $y.'/'.($y + 1);
            foreach (['genap' => 'Genap', 'ganjil' => 'Ganjil'] as $k => $label) {
                if ($k === 'genap' && $y === $start && (int) $school->localNow()->format('n') >= 7) {
                    continue; // semester genap tahun berjalan belum dimulai
                }
                $out['semester='.$k.'&tahun='.rawurlencode($tahun)] = "Semester {$label} {$tahun}";
            }
        }

        return $out;
    }

    /** Nama berkas aman: "Rekap Absensi X-FKK 1 - November 2026". */
    public static function filename(array $r): string
    {
        $label = $r['period']['kind'] === 'semester'
            ? preg_replace('/\s*\(.*\)$/', '', $r['period']['label'])
            : $r['period']['label'];

        return trim(preg_replace('/[^\pL\pN ._-]+/u', '-', 'Rekap Absensi '.$r['classroom']['name'].' - '.$label), ' -');
    }
}
