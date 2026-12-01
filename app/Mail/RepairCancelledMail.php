<?php

namespace App\Mail;

use App\Models\RepairRequest;                      // 報修單資料表模型
use Illuminate\Bus\Queueable;                      // 讓信件可以丟進「佇列」排隊慢慢寄（目前沒用到佇列，但保留標準寫法）
use Illuminate\Mail\Mailable;                      // 所有「信件」類別的父類別
use Illuminate\Mail\Mailables\Content;             // 信件內容（用哪個版面、帶哪些資料）
use Illuminate\Mail\Mailables\Envelope;            // 信封資訊（主旨等）
use Illuminate\Queue\SerializesModels;             // 讓信件裡的資料模型可以安全地存進佇列

/**
 * 報修單被取消（刪除）時寄給報修人的通知信。取消是軟刪除：報修人原本的連結打開會變成
 * 唯讀的「已取消」畫面，但如果沒有主動點回去看就不會知道，所以額外寄信提醒。
 * 寄件邏輯見 App\Services\RepairCancellationNotifier；版面在
 * resources/views/emails/repairs/cancelled.blade.php，文字在 lang/各語言資料夾/mail.php。
 */
class RepairCancelledMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public RepairRequest $repairRequest,
    ) {
    }

    /** 信封：決定主旨。 */
    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('mail.cancelled.subject', ['title' => $this->repairRequest->title]),
        );
    }

    /** 信件內容：用哪個 markdown 版面，以及要傳給版面哪些資料。 */
    public function content(): Content
    {
        return new Content(
            markdown: 'emails.repairs.cancelled',
            with: [
                'repairRequest' => $this->repairRequest,
            ],
        );
    }
}
