<?php

namespace App\Services;

use App\Enums\GenerationStatus;
use App\Enums\GenerationType;
use App\Enums\OutputStatus;
use App\Events\GenerationOutputFinished;
use App\Models\AiCreative;
use App\Models\CreatorProfile;
use App\Models\Generation;
use App\Models\GenerationOutput;
use App\Models\ImageJob;
use App\Models\WorkerJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Chốt kết quả của từng ảnh. Mỗi hàm idempotent: output đã chốt thì không làm gì nữa,
 * nên worker gửi lặp hay lệnh sweep chạy lặp cũng không đếm 2 lần. Thứ tự khóa: output -> generation.
 */
class GenerationFinalizer
{
    /** Mã lỗi khi người dùng hủy ảnh đang chờ (ImageBatchService::cancelQueued). */
    public const CANCELLED = 'CANCELLED';

    public function complete(int $outputId, string $imagePath, ?string $thumbPath, string $mime, int $sizeBytes): void
    {
        DB::transaction(function () use ($outputId, $imagePath, $thumbPath, $mime, $sizeBytes) {
            $output = GenerationOutput::query()->lockForUpdate()->find($outputId);
            if (! $output || $output->status->isFinal()) {
                return;
            }

            $generation = Generation::query()->lockForUpdate()->findOrFail($output->generation_id);

            $output->update([
                'status' => OutputStatus::Completed,
                'image_path' => $imagePath,
                'thumb_path' => $thumbPath,
                'mime' => $mime,
                'size_bytes' => $sizeBytes,
                'error_code' => null,
                'error_message' => null,
                'finished_at' => now(),
            ]);
            $this->closeJob($output->id, WorkerJob::COMPLETED);

            // Chỉ ảnh thành công của lượt tạo thật (không phải tạo thử) mới tính lượt sử dụng.
            if ($generation->type === GenerationType::Paid) {
                AiCreative::query()->whereKey($generation->creative_id)->increment('usage_count');
                CreatorProfile::query()->where('user_id', $generation->creator_id)->increment('usage_count');
            }

            $generation->success_count++;
            $this->settle($generation);

            GenerationOutputFinished::dispatch($output->id);
        });
    }

    public function fail(int $outputId, string $errorCode, string $errorMessage): void
    {
        DB::transaction(function () use ($outputId, $errorCode, $errorMessage) {
            $output = GenerationOutput::query()->lockForUpdate()->find($outputId);
            if (! $output || $output->status->isFinal()) {
                return;
            }

            $generation = Generation::query()->lockForUpdate()->findOrFail($output->generation_id);

            $output->update([
                'status' => OutputStatus::Failed,
                'error_code' => $errorCode,
                'error_message' => Str::limit($errorMessage, 490),
                'finished_at' => now(),
            ]);
            $this->closeJob($output->id, WorkerJob::FAILED, $errorCode, $errorMessage);

            $generation->failed_count++;
            $this->settle($generation);

            GenerationOutputFinished::dispatch($output->id);
        });
    }

    /** Đóng việc tạo ảnh (worker_jobs) đang chờ / đang làm của output khi ảnh chốt kết quả (xong, lỗi, huỷ, quá hạn). */
    private function closeJob(int $outputId, string $status, ?string $errorCode = null, ?string $errorMessage = null): void
    {
        ImageJob::query()->where('generation_output_id', $outputId)->whereIn('status', [WorkerJob::QUEUED, WorkerJob::PROCESSING])
            ->update([
                'status' => $status,
                'lease_expires_at' => null,
                'error_code' => $errorCode,
                'error_message' => $errorMessage !== null ? Str::limit($errorMessage, 490) : null,
                'finished_at' => now(),
            ]);
    }

    /**
     * Người dùng tự tải ảnh lên thay cho ảnh tạo lỗi: output thất bại thành hoàn tất, đếm lại generation.
     * Không tính lượt sử dụng (ảnh không do AI tạo). Gọi trong transaction đã khoá output FOR UPDATE.
     */
    public function recoverFailed(GenerationOutput $output): void
    {
        if ($output->status !== OutputStatus::Failed) {
            return;
        }

        $generation = Generation::query()->lockForUpdate()->findOrFail($output->generation_id);

        $output->update([
            'status' => OutputStatus::Completed,
            'error_code' => null,
            'error_message' => null,
            'finished_at' => now(),
        ]);

        $generation->failed_count = max(0, $generation->failed_count - 1);
        $generation->success_count++;
        $this->settle($generation);
        // Ảnh lỗi thành ảnh xong: lô kho lỗi có thể về kho
        GenerationOutputFinished::dispatch($output->id);
    }

    private function settle(Generation $generation): void
    {
        if ($generation->success_count + $generation->failed_count >= $generation->quantity) {
            $generation->status = $generation->success_count > 0 ? GenerationStatus::Completed : GenerationStatus::Failed;
            $generation->completed_at = now();
        } else {
            $generation->status = GenerationStatus::Processing;
        }

        $generation->save();
    }
}
