<?php

namespace Tests\Feature\Lead;

use App\Enums\AnalysisStatus;
use App\Enums\PageType;
use App\Models\Analysis;
use App\Models\AnalysisPage;
use App\Models\LeadSession;
use App\Models\Project;
use App\Models\Website;
use App\Models\WebsiteAnalysis;
use App\Notifications\Lead\LeadComparisonInquiryNotification;
use App\Notifications\Lead\LeadConsultationRequestedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * 依頼ED: B は画面にボタンを出さず、B になった時点で担当者へ自動通知する(POST /api/lead/inquiries は残す)。
 * 依頼DY: サイトが読めなかったときの「お問い合わせ(3〜5社の比較をお送りします)」。
 *  - B: 自社サイトが読めない(SELF_URL_UNREACHABLE) → POST /api/lead/inquiries
 *  - C: 競合サイトが読めない(competitor_notice) → 既存の POST /api/lead/analyses/{id}/consultation
 * どちらも社内へのメールは1回だけで、診断の回数(analyses_used・attempts_used)は変えない。
 */
class LeadComparisonInquiryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['lead.notification_to' => 'staff@example.com,sales@example.com']);
    }

    private function issueToken(): string
    {
        return $this->postJson('/api/lead/onboarding', [
            'company_name' => '株式会社サンプル',
            'contact_name' => '山田太郎',
            'email' => 'lead@example.com',
            'phone' => '03-0000-0000',
            'privacy_policy_agreed' => true,
        ])->json('data.token');
    }

    /** @return list<string> */
    private function mailLines(LeadComparisonInquiryNotification $notification): array
    {
        return $notification->toMail(new AnonymousNotifiable)->introLines;
    }

    // ---- B: 自社サイトが読めない ----

    private function startWithUnreachableSelf(string $token): TestResponse
    {
        // 実在するホスト名に403を返す(既存の SELF_URL_UNREACHABLE のテストと同じ理由)。
        Http::fake(['https://example.com' => Http::response('<html></html>', 403, ['Content-Type' => 'text/html'])]);

        return $this->postJson("/api/lead/analyses?token={$token}", [
            'self_url' => 'https://example.com',
            'competitor_url' => 'https://rival.example.org/recruit/',
        ]);
    }

    public function test_b_the_rejection_carries_the_new_message_without_inquiry_button_and_keeps_the_counts(): void
    {
        Notification::fake();
        $token = $this->issueToken();

        $response = $this->startWithUnreachableSelf($token);

        $response->assertStatus(422);
        $response->assertJsonPath('error_code', 'SELF_URL_UNREACHABLE');
        $response->assertJsonPath('message', config('lead.self_url_unreachable_message'));
        $response->assertJsonPath('self_unreachable.message', '担当者が状況を確認のうえ、御社サイトおよび競合サイトのレポートを作成し、改めてお送りいたします。今しばらくお待ちくださいますようお願いいたします。');
        // 依頼ED: お問い合わせボタンと、その確認・完了・エラーの文言は渡さない
        $this->assertNull($response->json('inquiry'));
        $this->assertStringNotContainsString('お問い合わせ（3〜5社の比較をお送りします）', $response->getContent());
        $this->assertSame([
            ['site' => 'self', 'label' => '御社サイト', 'status' => 'blocked', 'text' => '制限されていて、読み取れませんでした'],
            ['site' => 'competitor', 'label' => '競合サイト', 'status' => 'not_diagnosed', 'text' => '診断していません'],
        ], $response->json('site_rows'));

        $session = LeadSession::first();
        $this->assertSame(0, $session->analyses_used);
        $this->assertSame(0, $session->attempts_used);
        $this->assertSame(0, Analysis::count());
        $this->assertSame('https://example.com', $session->self_url_unreachable_context['self_url']);
        $this->assertSame('https://rival.example.org/recruit/', $session->self_url_unreachable_context['competitor_url']);
        $this->assertSame(403, $session->self_url_unreachable_context['http_status']);
    }

    public function test_b_without_a_competitor_url_only_the_own_site_row_is_returned(): void
    {
        Http::fake(['https://example.com' => Http::response('<html></html>', 403, ['Content-Type' => 'text/html'])]);
        $token = $this->issueToken();

        $response = $this->postJson("/api/lead/analyses?token={$token}", ['self_url' => 'https://example.com']);

        $response->assertStatus(422);
        $this->assertSame([
            ['site' => 'self', 'label' => '御社サイト', 'status' => 'blocked', 'text' => '制限されていて、読み取れませんでした'],
        ], $response->json('site_rows'));
    }

    public function test_b_sends_the_staff_notification_automatically_once_per_session(): void
    {
        Notification::fake();
        $token = $this->issueToken();

        $this->startWithUnreachableSelf($token)->assertStatus(422);
        // 同じセッションで2回 B になっても、増えない
        $this->startWithUnreachableSelf($token)->assertStatus(422);

        // 通知先2件に1回ずつ
        Notification::assertSentOnDemandTimes(LeadComparisonInquiryNotification::class, 2);
        Notification::assertSentOnDemandTimes(LeadConsultationRequestedNotification::class, 0);

        Notification::assertSentOnDemand(LeadComparisonInquiryNotification::class, function (LeadComparisonInquiryNotification $n) {
            $mail = $n->toMail(new AnonymousNotifiable);
            $lines = implode("\n", $mail->introLines);

            return $n->unreachableSide === 'self'
                && $n->analysisId === null
                && $n->adminUrl === null
                && str_contains($mail->subject, '自動通知')
                && str_contains($lines, 'お問い合わせの経路: 自社サイト読み取り不可・自動通知')
                && str_contains($lines, '会社名: 株式会社サンプル')
                && str_contains($lines, 'ご担当者名: 山田太郎')
                && str_contains($lines, 'メールアドレス: lead@example.com')
                && str_contains($lines, '自社サイトのURL: https://example.com')
                && str_contains($lines, '競合サイトのURL: https://rival.example.org/recruit/')
                && str_contains($lines, '読めなかったサイト: 自社サイト')
                && str_contains($lines, 'HTTPの状態コード: 403')
                && str_contains($lines, '診断番号: なし');
        });

        $session = LeadSession::first();
        $this->assertSame(0, $session->analyses_used);
        $this->assertSame(0, $session->attempts_used);
        $this->assertNotNull($session->consultation_requested_at);
    }

    public function test_b_a_notification_failure_does_not_change_the_response(): void
    {
        $this->mock(\App\Services\Lead\LeadNotificationService::class, fn ($m) => $m->shouldIgnoreMissing())
            ->shouldReceive('notifyComparisonInquiry')->andThrow(new \RuntimeException('smtp down'));
        $token = $this->issueToken();

        $this->startWithUnreachableSelf($token)
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'SELF_URL_UNREACHABLE');
    }

    public function test_b_the_inquiry_is_refused_when_the_self_site_was_never_found_unreachable(): void
    {
        Notification::fake();
        $token = $this->issueToken();

        $response = $this->postJson("/api/lead/inquiries?token={$token}");

        $response->assertStatus(422)->assertJsonPath('error_code', 'LEAD_INQUIRY_UNAVAILABLE');
        Notification::assertNothingSent();
        $this->assertNull(LeadSession::first()->consultation_requested_at);
    }

    public function test_b_the_inquiry_needs_a_valid_token(): void
    {
        $this->postJson('/api/lead/inquiries?token=wrong')->assertStatus(401);
    }

    public function test_b_logs_carry_no_personal_data(): void
    {
        Notification::fake();
        $token = $this->issueToken();
        Log::spy();

        $this->startWithUnreachableSelf($token);

        Log::shouldHaveReceived('info')->withArgs(function (string $message, array $context = []) {
            $flat = json_encode($context, JSON_UNESCAPED_UNICODE);

            return $message === 'Lead self unreachable auto notification sent'
                && ! str_contains($flat, 'example.com')
                && ! str_contains($flat, 'サンプル')
                && ! str_contains($flat, '山田');
        });
    }

    // ---- C: 競合サイトが読めない ----

    /** @return array{0: Analysis, 1: LeadSession} */
    private function blockedCompetitorAnalysis(string $token): array
    {
        $session = LeadSession::first();
        // 回数は CompetitorAccessService が戻したあと(0)の状態。
        $session->forceFill(['analyses_used' => 0, 'attempts_used' => 1])->save();
        $project = Project::factory()->create(['lead_session_id' => $session->id]);
        $analysis = Analysis::factory()->for($project)->create(['status' => AnalysisStatus::Completed]);
        WebsiteAnalysis::factory()->create([
            'analysis_id' => $analysis->id,
            'website_id' => Website::factory()->for($project)->create(['is_primary' => true, 'url' => 'https://self.example.com/recruit/'])->id,
        ]);
        $rival = WebsiteAnalysis::factory()->create([
            'analysis_id' => $analysis->id,
            'website_id' => Website::factory()->for($project)->create(['is_primary' => false, 'url' => 'https://rival.example.com/recruit/'])->id,
            'crawl_finished_reason' => 'robots_txt_unavailable',
            'crawl_finished_at' => now(),
        ]);
        AnalysisPage::factory()->create(['website_analysis_id' => $rival->id, 'page_type' => PageType::Robots, 'url' => 'https://rival.example.com/robots.txt', 'http_status' => 403]);

        return [$analysis->fresh(), $session->fresh()];
    }

    public function test_c_the_competitor_notice_carries_the_new_texts_without_buttons_data_and_sends_nothing_on_open(): void
    {
        Queue::fake();
        Notification::fake();
        $token = $this->issueToken();
        [$analysis] = $this->blockedCompetitorAnalysis($token);

        // 結果を何度開いても、通知は送らない(送るのは診断の確定時)
        foreach (range(1, 3) as $_) {
            $response = $this->getJson("/api/lead/analyses/{$analysis->id}/results?token={$token}");
        }

        $response->assertOk();
        $response->assertJsonPath('data.competitor_notice.code', 'competitor_access_blocked');
        $response->assertJsonPath('data.competitor_notice.message', '御社サイトの診断結果はPDFでご覧いただけます。');
        $response->assertJsonPath('data.competitor_notice.follow_up_message', '担当者が状況を確認のうえ、御社サイトおよび競合サイトのレポートを作成し、改めてお送りいたします。今しばらくお待ちくださいますようお願いいたします。');
        // 依頼EE: お問い合わせ・再診断のためのデータは渡さない
        $this->assertArrayNotHasKey('inquiry', (array) $response->json('data.competitor_notice'));
        $this->assertArrayNotHasKey('can_retry', (array) $response->json('data.competitor_notice'));
        $this->assertSame([
            ['site' => 'self', 'label' => '御社サイト', 'status' => 'ok', 'text' => '診断できました'],
            ['site' => 'competitor', 'label' => '競合サイト', 'status' => 'blocked', 'text' => '制限されていて、読み取れませんでした'],
        ], $response->json('data.competitor_notice.site_rows'));
        Notification::assertSentOnDemandTimes(LeadComparisonInquiryNotification::class, 0);
        $this->assertSame(0, LeadSession::first()->analyses_used);
    }

    public function test_c_finalize_sends_the_staff_notification_once_with_the_site_states(): void
    {
        Notification::fake();
        $token = $this->issueToken();
        [$analysis] = $this->blockedCompetitorAnalysis($token);
        $analysis->update(['status' => AnalysisStatus::Running]);
        $service = app(\App\Services\Lead\CompetitorAccessService::class);

        $this->assertTrue($service->notifyStaffIfCompetitorBlocked($analysis->fresh()));
        $this->assertFalse($service->notifyStaffIfCompetitorBlocked($analysis->fresh()));
        // 診断の確定ジョブからも、すでに送っていれば増えない
        (new \App\Jobs\Analysis\FinalizeAnalysisJob($analysis->id))->handle(app(\App\Services\Analysis\AnalysisPipeline::class));

        Notification::assertSentOnDemandTimes(LeadComparisonInquiryNotification::class, 2);
        Notification::assertSentOnDemand(LeadComparisonInquiryNotification::class, function (LeadComparisonInquiryNotification $n) use ($analysis) {
            $mail = $n->toMail(new AnonymousNotifiable);
            $lines = implode("\n", $mail->introLines);

            return $n->unreachableSide === 'competitor'
                && $n->analysisId === $analysis->id
                && str_contains($mail->subject, '【競合サイト読み取り不可・自動通知】株式会社サンプル様')
                && str_contains($lines, 'お問い合わせの経路: 競合サイト読み取り不可・自動通知')
                && str_contains($lines, '自社サイトのURL: https://self.example.com/recruit/')
                && str_contains($lines, '競合サイトのURL: https://rival.example.com/recruit/')
                && str_contains($lines, '御社サイトの状態: 診断できた')
                && str_contains($lines, '競合サイトの状態: 読み取れなかった');
        });
        $this->assertSame(0, LeadSession::first()->analyses_used);
    }

    public function test_c_finalize_triggers_the_notification_through_the_job_and_refunds_the_count(): void
    {
        Notification::fake();
        $token = $this->issueToken();
        [$analysis, $session] = $this->blockedCompetitorAnalysis($token);
        $session->forceFill(['analyses_used' => 1])->save();
        $analysis->update(['status' => AnalysisStatus::Running, 'lead_quota_consumed_at' => now()]);

        (new \App\Jobs\Analysis\FinalizeAnalysisJob($analysis->id))->handle(app(\App\Services\Analysis\AnalysisPipeline::class));

        Notification::assertSentOnDemandTimes(LeadComparisonInquiryNotification::class, 2);
        $this->assertSame(0, LeadSession::first()->analyses_used);
    }

    public function test_c_a_notification_failure_changes_neither_the_results_nor_the_finalize(): void
    {
        $token = $this->issueToken();
        [$analysis] = $this->blockedCompetitorAnalysis($token);
        $this->mock(\App\Services\Lead\LeadNotificationService::class, fn ($m) => $m->shouldIgnoreMissing())
            ->shouldReceive('notifyComparisonInquiry')->andThrow(new \RuntimeException('smtp down'));

        $this->assertFalse(app(\App\Services\Lead\CompetitorAccessService::class)->notifyStaffIfCompetitorBlocked($analysis->fresh()));
        $this->getJson("/api/lead/analyses/{$analysis->id}/results?token={$token}")
            ->assertOk()
            ->assertJsonPath('data.competitor_notice.code', 'competitor_access_blocked');
    }

    public function test_c_logs_carry_no_personal_data(): void
    {
        Notification::fake();
        $token = $this->issueToken();
        [$analysis] = $this->blockedCompetitorAnalysis($token);
        Log::spy();

        app(\App\Services\Lead\CompetitorAccessService::class)->notifyStaffIfCompetitorBlocked($analysis->fresh());

        Log::shouldHaveReceived('info')->withArgs(function (string $message, array $context = []) {
            $flat = json_encode($context, JSON_UNESCAPED_UNICODE);

            return $message === 'Lead competitor unreachable auto notification sent'
                && ! str_contains($flat, 'example.com')
                && ! str_contains($flat, 'サンプル')
                && ! str_contains($flat, '山田');
        });
    }

    public function test_c_the_inquiry_sends_the_comparison_mail_once_instead_of_the_consultation_mail_and_keeps_the_counts(): void
    {
        Notification::fake();
        $token = $this->issueToken();
        [$analysis] = $this->blockedCompetitorAnalysis($token);

        $first = $this->postJson("/api/lead/analyses/{$analysis->id}/consultation?token={$token}");
        $second = $this->postJson("/api/lead/analyses/{$analysis->id}/consultation?token={$token}");

        $first->assertOk()->assertJsonPath('data.already_requested', false);
        $second->assertOk()->assertJsonPath('data.already_requested', true);

        Notification::assertSentOnDemandTimes(LeadComparisonInquiryNotification::class, 2);
        Notification::assertSentOnDemandTimes(LeadConsultationRequestedNotification::class, 0);

        $analysisId = $analysis->id;
        Notification::assertSentOnDemand(LeadComparisonInquiryNotification::class, function (LeadComparisonInquiryNotification $n) use ($analysisId) {
            $mail = $n->toMail(new AnonymousNotifiable);
            $lines = implode("\n", $mail->introLines);

            return $n->unreachableSide === 'competitor'
                && $n->analysisId === $analysisId
                && $mail->actionUrl === route('admin.analyses.show', $analysisId)
                && str_contains($lines, '自社サイトのURL: https://self.example.com/recruit/')
                && str_contains($lines, '競合サイトのURL: https://rival.example.com/recruit/')
                && str_contains($lines, '読めなかったサイト: 競合サイト')
                && str_contains($lines, 'HTTPの状態コード: 403')
                && str_contains($lines, "診断番号: {$analysisId}");
        });

        $session = LeadSession::first();
        $this->assertSame(0, $session->analyses_used);
        $this->assertSame(1, $session->attempts_used);
    }

    public function test_after_a_b_notification_a_later_c_does_not_send_a_second_mail(): void
    {
        Notification::fake();
        $token = $this->issueToken();
        $this->startWithUnreachableSelf($token);
        [$analysis] = $this->blockedCompetitorAnalysis($token);

        $this->assertFalse(app(\App\Services\Lead\CompetitorAccessService::class)->notifyStaffIfCompetitorBlocked($analysis->fresh()));
        // 画面から送る既存の相談リクエストAPIも、送り済みなら2通目を出さない
        $this->postJson("/api/lead/analyses/{$analysis->id}/consultation?token={$token}")
            ->assertOk()->assertJsonPath('data.already_requested', true);

        Notification::assertSentOnDemandTimes(LeadComparisonInquiryNotification::class, 2);
    }
}
