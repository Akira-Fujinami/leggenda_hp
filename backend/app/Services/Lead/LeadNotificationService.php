<?php

namespace App\Services\Lead;

use App\Enums\ReportFormat;
use App\Enums\ReportGenerationStatus;
use App\Mail\BrandWheelAnalysisCompletedMail;
use App\Mail\BrandWheelLeadAnalysisCompletedMail;
use App\Mail\BrandWheelLeadDiagnosisCompletedMail;
use App\Models\BrandWheelAnalysisResult;
use App\Models\LeadSession;
use App\Models\Report;
use App\Notifications\Lead\LeadAnalysisStartedNotification;
use App\Notifications\Lead\LeadComparisonInquiryNotification;
use App\Notifications\Lead\LeadConsultationRequestedNotification;
use App\Notifications\Lead\LeadDiagnosisUnavailableNotification;
use App\Notifications\Lead\LeadDiagnosisUnavailableStaffNotification;
use App\Services\BrandWheel\BrandWheelEmailContentBuilder;
use App\Services\BrandWheel\BrandWheelHexagonRenderer;
use App\Services\BrandWheel\BrandWheelHexagonSvgBuilder;
use App\Services\BrandWheel\BrandWheelLeadEmailContentBuilder;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * 診断開始・相談リクエストの社内通知を送る唯一の入口。
 *
 * 宛先(config('lead.notification_to'))が未設定の場合は、実装は完成して
 * いても実配信は行われない ―― その場合は警告ログのみを残し、例外は
 * 投げない(呼び出し側=Controllerは常に例外を気にせず呼べる)。
 * 通知自体はキュー経由(notificationsキュー)のため、dispatch自体が
 * リードへのHTTPレスポンスを遅延・失敗させることもない。
 */
class LeadNotificationService
{
    public function notifyAnalysisStarted(LeadSession $leadSession, int $analysisId, string $rawToken): void
    {
        $this->dispatch($leadSession, 'analysis_started', function (string $recipient) use ($leadSession, $analysisId, $rawToken) {
            Notification::route('mail', $recipient)->notify(new LeadAnalysisStartedNotification(
                leadSessionId: $leadSession->id,
                companyName: $leadSession->company_name,
                contactName: $leadSession->contact_name,
                email: $leadSession->email,
                analysisId: $analysisId,
                resultsUrl: $this->resultsUrl($rawToken),
            ));
        });
    }

    /**
     * 2026-08-24追加: 自社サイトの診断結果を提供できなかったことをリード
     * 本人へ伝える(LeadAnalysisController::maybeDispatchReportGeneration()
     * から、BrandWheelReportEligibility::isReportable()がfalseになった
     * 時点で1診断につき1回呼ぶ)。
     */
    public function notifyDiagnosisUnavailableToLead(LeadSession $leadSession, string $rawToken): void
    {
        Notification::route('mail', $leadSession->email)->notify(new LeadDiagnosisUnavailableNotification(
            leadSessionId: $leadSession->id,
            companyName: $leadSession->company_name,
            resultsUrl: $this->resultsUrl($rawToken),
        ));
    }

    /**
     * 2026-08-24追加: 自社サイトの診断結果を提供できなかったことを社内
     * 共有メールボックスへ通知する。config('lead.notify_staff_on_diagnosis_
     * unavailable')で無効化できる(既定true)。$reasonSummaryは人が読める
     * 日本語の要約のみ(内部のstatus文字列・例外メッセージは渡さないこと)。
     */
    public function notifyDiagnosisUnavailableToStaff(
        LeadSession $leadSession,
        int $analysisId,
        string $reasonSummary,
        string $adminUrl,
    ): void {
        if (! (bool) config('lead.notify_staff_on_diagnosis_unavailable', true)) {
            return;
        }

        $this->dispatch($leadSession, 'diagnosis_unavailable', function (string $recipient) use ($leadSession, $analysisId, $reasonSummary, $adminUrl) {
            Notification::route('mail', $recipient)->notify(new LeadDiagnosisUnavailableStaffNotification(
                leadSessionId: $leadSession->id,
                companyName: $leadSession->company_name,
                contactName: $leadSession->contact_name,
                email: $leadSession->email,
                analysisId: $analysisId,
                reasonSummary: $reasonSummary,
                adminUrl: $adminUrl,
            ));
        });
    }

    public function notifyConsultationRequested(LeadSession $leadSession, int $analysisId, string $rawToken, string $scoreSummary): void
    {
        $this->dispatch($leadSession, 'consultation_requested', function (string $recipient) use ($leadSession, $analysisId, $rawToken, $scoreSummary) {
            Notification::route('mail', $recipient)->notify(new LeadConsultationRequestedNotification(
                leadSessionId: $leadSession->id,
                companyName: $leadSession->company_name,
                contactName: $leadSession->contact_name,
                email: $leadSession->email,
                phone: $leadSession->phone,
                industry: $leadSession->industry,
                employeeRange: $leadSession->employee_range,
                analysisId: $analysisId,
                scoreSummary: $scoreSummary,
                resultsUrl: $this->resultsUrl($rawToken),
            ));
        });
    }

    /**
     * 依頼DY: サイトが読めなかったお客様からの「お問い合わせ(3〜5社の比較をお送りします)」を社内の通知先へ送る。
     * 1回だけ送る判定(consultation_requested_at)は呼び出し元が先に済ませること。
     *
     * @param  array{self_url: string, competitor_url: ?string, unreachable_side: 'self'|'competitor', http_status: ?int, analysis_id: ?int, admin_url: ?string, source?: string}  $context
     */
    public function notifyComparisonInquiry(LeadSession $leadSession, array $context): void
    {
        $this->dispatch($leadSession, 'comparison_inquiry', function (string $recipient) use ($leadSession, $context) {
            Notification::route('mail', $recipient)->notify(new LeadComparisonInquiryNotification(
                leadSessionId: $leadSession->id,
                companyName: $leadSession->company_name,
                contactName: $leadSession->contact_name,
                email: $leadSession->email,
                phone: $leadSession->phone,
                industry: $leadSession->industry,
                employeeRange: $leadSession->employee_range,
                selfUrl: $context['self_url'],
                competitorUrl: $context['competitor_url'],
                unreachableSide: $context['unreachable_side'],
                httpStatus: $context['http_status'],
                analysisId: $context['analysis_id'],
                adminUrl: $context['admin_url'],
                source: $context['source'] ?? 'button',
            ));
        });
    }

    /**
     * ブランド・ホイール(6軸)分析結果を社内スタッフへ送る2通目メール。
     * 1通目(notifyConsultationRequested)とは異なり、キュー経由の非同期通知
     * ではなく同期送信にする ―― 呼び出し元(GenerateBrandWheelAnalysisJob)が
     * 既にaiキュー上のJobとして実行中であり、ここでさらにnotificationsキューへ
     * 積んでも二重に待たせるだけで利点が無いため。
     *
     * 送信の成否をboolで返す ―― 呼び出し元がstaff_notified_atを更新して
     * よいかどうかの判断に使う(失敗時はnullのままにして再送可能にする、
     * 2026-07-30の指摘)。
     */
    public function notifyBrandWheelAnalysisCompleted(
        BrandWheelAnalysisResult $result,
        string $companyName,
        string $contactName,
        string $targetUrl,
    ): bool {
        // 依頼DO: 宛先は複数可(カンマ区切り)。
        $recipients = \App\Support\LeadNotificationRecipients::all();

        if ($recipients === []) {
            Log::warning('Lead notification skipped: LEAD_NOTIFICATION_TO is not configured', [
                'event' => 'brand_wheel_analysis_completed',
                'brand_wheel_analysis_result_id' => $result->id,
            ]);

            return false;
        }

        try {
            $data = app(BrandWheelEmailContentBuilder::class)->build($result, $companyName, $contactName, $targetUrl);

            $png = null;
            if (! $data['insufficientInput']) {
                $svg = app(BrandWheelHexagonSvgBuilder::class)->build($result);
                $png = app(BrandWheelHexagonRenderer::class)->renderPng($svg);
            }

            Mail::to($recipients)->send(new BrandWheelAnalysisCompletedMail($data, $png));

            return true;
        } catch (Throwable $e) {
            report($e);

            Log::warning('Brand wheel analysis completed notification failed to send', [
                'brand_wheel_analysis_result_id' => $result->id,
            ]);

            return false;
        }
    }

    /**
     * ブランド・ホイール(6軸)分析結果をリード企業自身へ送るメール。
     * 社内スタッフ向け(notifyBrandWheelAnalysisCompleted)とは受信者・送信条件・
     * 内容がすべて独立しており、片方の成否がもう片方に影響しない
     * (staff_notified_at/lead_notified_atを別々に持つ設計、2026-07-30の指摘)。
     *
     * BrandWheelLeadEmailContentBuilder::canSend()をこのメソッド自身の中でも
     * 再確認する ―― 「6軸すべて読み取れませんでした」等の内容を社外へ送ることは
     * いかなる場合もしない、という絶対のルールを、呼び出し側の判断だけに
     * 委ねず境界そのもので強制するため。
     */
    public function notifyBrandWheelAnalysisCompletedToLead(
        BrandWheelAnalysisResult $result,
        ?string $leadEmail,
        string $targetUrl,
    ): bool {
        $contentBuilder = app(BrandWheelLeadEmailContentBuilder::class);

        if (! $contentBuilder->canSend($result)) {
            Log::info('Brand wheel lead notification skipped: not eligible to send', [
                'brand_wheel_analysis_result_id' => $result->id,
                'reason' => $contentBuilder->blockedReason($result),
            ]);

            return false;
        }

        if ($leadEmail === null || $leadEmail === '') {
            Log::warning('Brand wheel lead notification skipped: no lead email address available', [
                'brand_wheel_analysis_result_id' => $result->id,
            ]);

            return false;
        }

        try {
            $data = $contentBuilder->build($result, $targetUrl);

            Mail::to($leadEmail)->send(new BrandWheelLeadAnalysisCompletedMail($data));

            return true;
        } catch (Throwable $e) {
            report($e);

            Log::warning('Brand wheel lead notification failed to send', [
                'brand_wheel_analysis_result_id' => $result->id,
            ]);

            return false;
        }
    }

    /**
     * 依頼AS-2(2026-09-03): 「診断が完了しました」メール。相談リクエストの
     * 有無にかかわらず送る(LeadDiagnosisCompletedNotifier参照)。
     * notifyBrandWheelAnalysisCompletedToLead()と同じくBrandWheelLead
     * EmailContentBuilder::canSend()をここでも再確認する(境界そのもので
     * 強制する既存方針)。Mailableのみが異なり(相談リクエストを前提にしない
     * 中立的な文面)、送信条件・データの組み立ては完全に共通。
     *
     * 依頼AW-1(2026-09-04): 診断レポート(PDF)を添付する。添付が取れない
     * (レポート行が無い/未完了/ディスク上にファイルが無い)場合でも、
     * メール送信自体は失敗させない ―― 添付なしで本文だけ送る
     * (resolvePdfAttachment()が理由をwarningログに残す)。
     */
    public function notifyDiagnosisCompletedToLead(
        BrandWheelAnalysisResult $result,
        ?string $leadEmail,
        string $targetUrl,
    ): bool {
        $contentBuilder = app(BrandWheelLeadEmailContentBuilder::class);

        if (! $contentBuilder->canSend($result)) {
            Log::info('Lead diagnosis completed notification skipped: not eligible to send', [
                'brand_wheel_analysis_result_id' => $result->id,
                'reason' => $contentBuilder->blockedReason($result),
            ]);

            return false;
        }

        if ($leadEmail === null || $leadEmail === '') {
            Log::warning('Lead diagnosis completed notification skipped: no lead email address available', [
                'brand_wheel_analysis_result_id' => $result->id,
            ]);

            return false;
        }

        try {
            $data = $contentBuilder->build($result, $targetUrl);
            $pdfAttachment = $this->resolvePdfAttachment($result->analysis_id);

            Mail::to($leadEmail)->send(new BrandWheelLeadDiagnosisCompletedMail($data, $pdfAttachment));

            return true;
        } catch (Throwable $e) {
            report($e);

            Log::warning('Lead diagnosis completed notification failed to send', [
                'brand_wheel_analysis_result_id' => $result->id,
            ]);

            return false;
        }
    }

    private function resultsUrl(string $rawToken): string
    {
        $frontendUrl = rtrim((string) config('cors.frontend_url'), '/');

        return "{$frontendUrl}/lead/diagnose?token={$rawToken}";
    }

    /**
     * 依頼AW-1(2026-09-04): リード向け完了メールに添付する診断レポート
     * (PDF)を解決する。Word(docx)は対象外(依頼者指定 ―― リードへ渡すのは
     * PDFのみ)。取れない場合はnullを返し、呼び出し元は添付なしで本文だけ
     * 送る(メール送信自体を失敗させない、依頼AW-1の要件)。
     *
     * $analysisIdは(BrandWheelAnalysisResult.analysis_idがnullable列のため)
     * ?intで受ける ―― intに固定すると、万一analysis_idが取れていない結果を
     * 渡された場合にTypeErrorとなり、添付が無いだけで済むはずの状況で
     * メール送信自体を失敗させてしまう(この関数の存在意義に反する)。
     *
     * ログにはanalysis_idと理由のみを残す ―― メールアドレス・会社名・
     * 担当者名・ファイルの中身は一切含めない(依頼AW-1の要件)。
     */
    private function resolvePdfAttachment(?int $analysisId): ?Attachment
    {
        if ($analysisId === null) {
            Log::warning('Lead diagnosis completed notification: pdf attachment unavailable', [
                'analysis_id' => null,
                'reason' => 'no_analysis_id',
            ]);

            return null;
        }

        $report = Report::query()
            ->where('analysis_id', $analysisId)
            ->where('format', ReportFormat::Pdf->value)
            ->first();

        if ($report === null) {
            Log::warning('Lead diagnosis completed notification: pdf attachment unavailable', [
                'analysis_id' => $analysisId,
                'reason' => 'no_report_row',
            ]);

            return null;
        }

        if ($report->status !== ReportGenerationStatus::Completed) {
            Log::warning('Lead diagnosis completed notification: pdf attachment unavailable', [
                'analysis_id' => $analysisId,
                'reason' => 'report_not_completed',
            ]);

            return null;
        }

        if (! Storage::disk('analysis')->exists($report->storage_path)) {
            Log::warning('Lead diagnosis completed notification: pdf attachment unavailable', [
                'analysis_id' => $analysisId,
                'reason' => 'file_missing_on_disk',
            ]);

            return null;
        }

        return Attachment::fromStorageDisk('analysis', $report->storage_path)
            ->as('診断レポート.pdf')
            ->withMime('application/pdf');
    }

    private function dispatch(LeadSession $leadSession, string $event, \Closure $send): void
    {
        // 依頼DO: 宛先は複数可(カンマ区切り)。1件ずつ送る(1件の失敗が他の宛先を止めない)。
        $recipients = \App\Support\LeadNotificationRecipients::all();

        if ($recipients === []) {
            Log::warning('Lead notification skipped: LEAD_NOTIFICATION_TO is not configured', [
                'event' => $event,
                'lead_session_id' => $leadSession->id,
            ]);

            return;
        }

        foreach ($recipients as $recipient) {
            try {
                $send($recipient);
            } catch (Throwable $e) {
                report($e);

                Log::warning('Lead notification dispatch failed', [
                    'event' => $event,
                    'lead_session_id' => $leadSession->id,
                ]);
            }
        }
    }
}
