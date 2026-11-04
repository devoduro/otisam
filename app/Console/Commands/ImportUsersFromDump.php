<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Copies real accounts and their learning history from another Otisam database
 * (a phpMyAdmin dump restored into a scratch schema) into this one.
 *
 * Accounts already here (same phone or email) are left alone, demo and factory
 * accounts are skipped, and every id is remapped so nothing collides.
 */
class ImportUsersFromDump extends Command
{
    protected $signature = 'otisam:import-users {source : Database the dump was restored into}
                            {--commit : Write the changes (without this the run is rolled back)}';

    protected $description = 'Import real users, profiles, roles, practice attempts and answers from a restored Otisam dump';

    public function handle(): int
    {
        $src = $this->argument('source');
        if (! preg_match('/^[A-Za-z0-9_]+$/', $src)) {
            $this->error('Source must be a plain database name.');

            return self::FAILURE;
        }
        if (! DB::select('select 1 from information_schema.schemata where schema_name = ?', [$src])) {
            $this->error("Database {$src} does not exist.");

            return self::FAILURE;
        }

        DB::beginTransaction();

        try {
            $report = $this->import($src);
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        foreach ($report as $label => $n) {
            $this->line(sprintf('  %-28s %d', $label, $n));
        }

        if ($this->option('commit')) {
            DB::commit();
            $this->info('Imported.');
        } else {
            DB::rollBack();
            $this->warn('Dry run: nothing written. Re-run with --commit to apply.');
        }

        return self::SUCCESS;
    }

    /** @return array<string,int> */
    private function import(string $src): array
    {
        $report = ['users imported' => 0, 'users already present' => 0, 'demo accounts skipped' => 0,
            'student profiles' => 0, 'teacher profiles' => 0, 'roles' => 0, 'attempts' => 0, 'answers' => 0, 'answers skipped' => 0, 'login events' => 0];

        $rows = DB::table("{$src}.users")->orderBy('id')->get();
        $map = [];

        foreach ($rows as $u) {
            if ($this->isDemo($u)) {
                $report['demo accounts skipped']++;

                continue;
            }

            $existing = DB::table('users')
                ->when($u->phone, fn ($q) => $q->where('phone', $u->phone))
                ->when(! $u->phone && $u->email, fn ($q) => $q->where('email', $u->email))
                ->when($u->phone && $u->email, fn ($q) => $q->orWhere('email', $u->email))
                ->first();

            if ($existing) {
                $report['users already present']++;

                continue;
            }

            $data = (array) $u;
            unset($data['id']);
            $data['referred_by'] = null;
            if ($data['referral_code'] && DB::table('users')->where('referral_code', $data['referral_code'])->exists()) {
                $data['referral_code'] = null;
            }
            $map[$u->id] = DB::table('users')->insertGetId($data);
            $report['users imported']++;
        }

        foreach ($rows as $u) {
            if (isset($map[$u->id]) && $u->referred_by && isset($map[$u->referred_by])) {
                DB::table('users')->where('id', $map[$u->id])->update(['referred_by' => $map[$u->referred_by]]);
            }
        }

        foreach ($map as $old => $new) {
            if ($p = DB::table("{$src}.student_profiles")->where('user_id', $old)->first()) {
                $d = (array) $p;
                $d['user_id'] = $new;
                DB::table('student_profiles')->insert($d);
                $report['student profiles']++;
            }

            if ($p = DB::table("{$src}.teacher_profiles")->where('user_id', $old)->first()) {
                $d = (array) $p;
                $d['user_id'] = $new;
                $d['verified_by'] = null;
                if ($d['slug'] && DB::table('teacher_profiles')->where('slug', $d['slug'])->exists()) {
                    $d['slug'] = null;
                }
                DB::table('teacher_profiles')->insert($d);
                $report['teacher profiles']++;
            }

            foreach (DB::table("{$src}.model_has_roles")->where('model_id', $old)->get() as $r) {
                DB::table('model_has_roles')->insertOrIgnore([
                    'role_id' => $r->role_id, 'model_type' => $r->model_type, 'model_id' => $new,
                ]);
                $report['roles']++;
            }

            foreach (DB::table("{$src}.login_events")->where('user_id', $old)->get() as $e) {
                $d = (array) $e;
                unset($d['id']);
                $d['user_id'] = $new;
                DB::table('login_events')->insert($d);
                $report['login events']++;
            }

            foreach (DB::table("{$src}.quiz_attempts")->where('user_id', $old)->orderBy('id')->get() as $a) {
                $d = (array) $a;
                $oldAttempt = $d['id'];
                unset($d['id']);
                $d['user_id'] = $new;
                $d['exam_paper_id'] = $a->exam_paper_id ? $this->paperId($src, $a->exam_paper_id) : null;
                $attemptId = DB::table('quiz_attempts')->insertGetId($d);
                $report['attempts']++;

                if (! Schema::hasTable('quiz_attempt_answers')) {
                    continue;
                }

                foreach (DB::table("{$src}.quiz_attempt_answers")->where('quiz_attempt_id', $oldAttempt)->get() as $ans) {
                    $qid = DB::table('questions')
                        ->where('ulid', DB::table("{$src}.questions")->where('id', $ans->question_id)->value('ulid'))
                        ->value('id');
                    if (! $qid) {
                        $report['answers skipped']++;

                        continue;
                    }
                    DB::table('quiz_attempt_answers')->insert([
                        'quiz_attempt_id' => $attemptId, 'question_id' => $qid, 'given' => $ans->given,
                        'is_correct' => $ans->is_correct, 'created_at' => $ans->created_at,
                    ]);
                    $report['answers']++;
                }
            }
        }

        return $report;
    }

    private function isDemo(object $u): bool
    {
        $email = strtolower((string) $u->email);

        return $email !== '' && (str_ends_with($email, '@otisam.test')
            || str_contains($email, '@example.'));
    }

    /** Papers have no ulid: match on subject, number and title. */
    private function paperId(string $src, int $oldId): ?int
    {
        $p = DB::table("{$src}.exam_papers")->find($oldId);

        return $p ? DB::table('exam_papers')
            ->where('subject_id', $p->subject_id)->where('number', $p->number)->where('title', $p->title)
            ->value('id') : null;
    }
}
