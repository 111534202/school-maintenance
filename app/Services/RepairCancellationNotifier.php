<?php

namespace App\Services;

use App\Mail\RepairCancelledMail;            // 「取消通知」信件的內容與版面（見 app/Mail）
use App\Models\RepairRequest;                // 報修單資料表模型
use Illuminate\Support\Facades\Mail;         // Laravel 的寄信功能
use Throwable;

/**
 * 報修單取消（刪除）後寄送通知信給報修人：取消是軟刪除，報修人原本的連結打開會變成唯讀的
 * 「已取消」畫面，但不會主動收到任何提示，所以額外寄信讓他知道。沒有報修人（系統自動轉入、
 * 沒有真人報修的案件）就不寄。
 *
 * 和 RepairAssignmentNotifier 一樣：信寄不出去不會讓取消失敗，這裡只記錄錯誤並回傳 false。
 */
class RepairCancellationNotifier
{
    /** 寄出取消通知信。寄成功回傳 true；沒有報修人或寄失敗回傳 false（寄失敗只記錄錯誤）。 */
    public function notify(RepairRequest $repairRequest): bool
    {
        $requester = $repairRequest->requester;
        if (! $requester?->email) {
            return false;
        }

        try {
            Mail::to($requester->email)->send(new RepairCancelledMail($repairRequest));

            return true;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }
}
