<?php

namespace App\Notifications\Lead;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 依頼DY: サイト(自社または競合)が読めなかったお客様が「お問い合わせ(3〜5社の比較をお送りします)」を押したことを、
 * 社内の通知先へ知らせる。営業はこれを見て、管理画面から3〜5社比較を作ってお送りする。
 *
 * 載せるもの: 会社名・担当者名・連絡先(相談リクエストのメールと同じ範囲)、入力された自社URL・競合URL、
 * どちらのサイトが読めなかったか、その理由(HTTPの状態コード)、診断番号と管理画面のリンク(診断があるときだけ)。
 * 文言は config('lead.comparison_inquiry.staff')。notifications キューで送るので、送信の成否はお客様への応答に影響しない。
 */
class LeadComparisonInquiryNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  'self'|'competitor'  $unreachableSide
     */
    public function __construct(
        public readonly int $leadSessionId,
        public readonly string $companyName,
        public readonly string $contactName,
        public readonly string $email,
        public readonly ?string $phone,
        public readonly ?string $industry,
        public readonly ?string $employeeRange,
        public readonly string $selfUrl,
        public readonly ?string $competitorUrl,
        public readonly string $unreachableSide,
        public readonly ?int $httpStatus,
        public readonly ?int $analysisId,
        public readonly ?string $adminUrl,
        public readonly string $source = 'button',
    ) {
        $this->onQueue('notifications');
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $t = (array) config('lead.comparison_inquiry.staff');

        $auto = str_starts_with($this->source, 'auto_');

        $message = (new MailMessage)
            ->subject(str_replace(':company', $this->companyName, (string) ($auto ? ($t['subject_auto'][$this->source] ?? $t['subject']) : $t['subject'])))
            ->greeting((string) ($auto ? ($t['greeting_auto'][$this->source] ?? $t['greeting']) : $t['greeting']))
            ->line((string) $t['intro'])
            ->line((string) $t['source_label'].(string) ($t['source'][$this->source] ?? $this->source))
            ->line("会社名: {$this->companyName}")
            ->line("ご担当者名: {$this->contactName}")
            ->line("メールアドレス: {$this->email}");

        if ($this->phone !== null && $this->phone !== '') {
            $message->line("電話番号: {$this->phone}");
        }
        if ($this->industry !== null && $this->industry !== '') {
            $message->line("業種: {$this->industry}");
        }
        if ($this->employeeRange !== null && $this->employeeRange !== '') {
            $message->line("従業員規模: {$this->employeeRange}");
        }

        $message
            ->line("自社サイトのURL: {$this->selfUrl}")
            ->line('競合サイトのURL: '.($this->competitorUrl !== null && $this->competitorUrl !== '' ? $this->competitorUrl : (string) $t['no_competitor_url']))
            ->line((string) $t['self_state_label'].(string) $t['state'][$this->unreachableSide === 'self' ? 'blocked' : 'ok'])
            ->line((string) $t['competitor_state_label'].(string) $t['state'][$this->unreachableSide === 'competitor' ? 'blocked' : 'not_diagnosed'])
            ->line('読めなかったサイト: '.(string) ($t['unreachable_side'][$this->unreachableSide] ?? $this->unreachableSide))
            ->line('理由: '.($this->httpStatus !== null
                ? str_replace(':status', (string) $this->httpStatus, (string) $t['reason_with_status'])
                : (string) $t['reason_without_status']))
            ->line('診断番号: '.($this->analysisId !== null ? (string) $this->analysisId : (string) $t['no_analysis']));

        if ($this->adminUrl !== null) {
            $message->action((string) $t['admin_link_label'], $this->adminUrl);
        }

        return $message;
    }

    public function failed(Throwable $exception): void
    {
        report($exception);

        Log::warning('LeadComparisonInquiryNotification failed to send', [
            'lead_session_id' => $this->leadSessionId,
        ]);
    }
}
