<?php

namespace Tests\Feature;

use App\Models\TopicJob;
use App\Models\User;
use App\Models\Worker;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Công tắc tạm dừng worker của từng tài khoản (2026-12-04): tắt -> worker không nhận việc mới của tài khoản đó. */
class WorkerPauseTest extends TestCase
{
    private function worker(string $token)
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token)->getJson('/api/v1/worker-jobs');
    }

    private function queueTopicJob(User $shop): TopicJob
    {
        return TopicJob::query()->create(['user_id' => $shop->id, 'status' => 'queued', 'payload' => ['count' => 3]]);
    }

    public function test_paused_account_jobs_wait_and_other_accounts_keep_running(): void
    {
        $paused = $this->creator();
        $other = $this->creator();
        [$worker, $token] = Worker::register('chu-de-'.Str::random(4), Worker::TYPE_TOPIC);
        $worker->users()->attach([$paused->id, $other->id]);

        $this->actingAs($paused)->getJson('/api/v1/creator/workers/pause')->assertOk()->assertJsonPath('data.paused', false);
        $this->actingAs($paused)->putJson('/api/v1/creator/workers/pause', ['paused' => 'x'])->assertUnprocessable();
        $this->actingAs($paused)->putJson('/api/v1/creator/workers/pause', ['paused' => true])->assertOk()
            ->assertJsonPath('data.paused', true);
        $this->assertNotNull($paused->fresh()->workers_paused_at);

        $pausedJob = $this->queueTopicJob($paused);
        $otherJob = $this->queueTopicJob($other);

        // Worker dùng chung: chỉ nhận việc của tài khoản không tạm dừng
        $this->worker($token)->assertOk()->assertJsonPath('data.id', $otherJob->id);
        $this->worker($token)->assertNoContent();
        $this->assertSame('queued', $pausedJob->fresh()->status);

        // Việc đang làm của tài khoản vẫn trả kết quả được khi tắt
        $this->actingAs($paused)->putJson('/api/v1/creator/workers/pause', ['paused' => false])->assertOk()
            ->assertJsonPath('data.paused', false)->assertJsonPath('data.paused_at', null);
        $this->worker($token)->assertOk()->assertJsonPath('data.id', $pausedJob->id);
        $this->actingAs($paused)->putJson('/api/v1/creator/workers/pause', ['paused' => true])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson("/api/v1/worker-jobs/{$pausedJob->id}", ['status' => 'completed', 'topics' => [['name' => 'Đi làm']]])
            ->assertOk();
        $this->assertSame('completed', $pausedJob->fresh()->status);
    }
}
