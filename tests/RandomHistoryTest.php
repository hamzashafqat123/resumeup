<?php

declare(strict_types=1);

namespace Tests;

use App\Uploads\Cleaner;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\Model;

/** Random requests, right ones and wrong ones, are sent to the real protocol and to a model of it made of PHP arrays. */
final class RandomHistoryTest extends TestCase
{
    public function test_the_server_answers_like_the_model(): void
    {
        $seen = [];
        for ($seed = 1; $seed <= (int) (getenv('TEST_HISTORIES') ?: 40); $seed++) {
            mt_srand($seed);
            DB::unprepared('TRUNCATE uploads, events, files');
            $model = new Model;
            for ($step = 1; $step <= 60; $step++) {
                $what = "history {$seed}, step {$step}";
                match (true) {
                    count($model->uploads) < 2 || mt_rand(0, 9) === 0 => $this->create($model),
                    mt_rand(0, 19) === 0 => $this->remove($model, $what),
                    mt_rand(0, 19) === 0 => $this->expire($model),
                    default => $seen[] = $this->send($model, $what),
                };
                $this->compare($model, $what);
            }
            Artisan::call('uploads:work', ['--once' => true]);
            $this->assertEqualsCanonicalizing($model->announced, DB::table('files')->pluck('upload_id')->all(), "history {$seed}");
        }
        $this->assertEqualsCanonicalizing([204, 400, 409, 410, 413, 460], array_values(array_unique($seen)), 'The histories must meet every answer');
    }

    private function create(Model $model): void
    {
        $length = mt_rand(0, 5) === 0 ? 0 : mt_rand(1, 45);
        if ($model->open() >= 15) {
            return;
        }
        $model->create($this->createUpload($length), $length);
    }

    private function remove(Model $model, string $what): void
    {
        $id = $model->any();
        $this->assertSame($model->delete($id), $this->tus('DELETE', $id)->status, $what);
    }

    private function expire(Model $model): void
    {
        $id = $model->any();
        DB::update("UPDATE uploads SET expires_at = now() - interval '1 second' WHERE id = ?", [$id]);
        $this->app->make(Cleaner::class)->run();
        $model->expire($id);
    }

    /** @return int the status of the answer */
    private function send(Model $model, string $what): int
    {
        $id = $model->any();
        $left = max(0, $model->uploads[$id]['length'] - strlen($model->uploads[$id]['bytes']));
        $offset = strlen($model->uploads[$id]['bytes']) + (mt_rand(0, 4) === 0 ? mt_rand(-3, 3) : 0);
        $offset = max(0, $offset);
        $bytes = mt_rand(0, 3) === 0 ? self::data($left, $what) : self::data(mt_rand(0, $left + 2), $what);
        $announced = mt_rand(0, 3) === 0 ? strlen($bytes) + mt_rand(1, 5) : strlen($bytes);
        $announced = mt_rand(0, 9) === 0 ? null : $announced;
        $checksum = [null, null, null, 'right', 'wrong'][mt_rand(0, 4)];

        $headers = $announced === null ? ['content-length' => ''] : [];
        if ($checksum !== null) {
            $headers['upload-checksum'] = 'sha1 '.base64_encode(sha1($checksum === 'right' ? $bytes : $bytes.'!', true));
        }
        $answer = $this->append($id, $offset, $bytes, $headers, $announced);
        $this->assertSame($model->send($id, $offset, $bytes, $announced, $checksum), $answer->status, "{$what}: {$answer->body}");

        return $answer->status;
    }

    private function compare(Model $model, string $what): void
    {
        foreach ($model->uploads as $id => $expected) {
            $row = DB::table('uploads')->where('id', $id)->first();
            $this->assertSame([$expected['state'], strlen($expected['bytes'])], [$row?->state, $row?->stored], $what);
            if ($expected['state'] !== 'gone') {
                $file = (string) file_get_contents($this->directory.DIRECTORY_SEPARATOR.$id);
                $this->assertSame($expected['bytes'], substr($file, 0, strlen($expected['bytes'])), $what);
                $this->assertSame($expected['state'] === 'finished' ? hash('sha256', $file) : null, $row?->sha256, $what);
            }
        }
        $this->assertEqualsCanonicalizing($model->announced, DB::table('events')->pluck('upload_id')->all(), $what);
    }
}
