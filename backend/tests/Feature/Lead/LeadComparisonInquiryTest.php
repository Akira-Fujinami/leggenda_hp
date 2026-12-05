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

    public function test_b_the_rejection_carries_the_inquiry_texts_from_config_and_keeps_the_counts(): void
    {
        $token = $this->issueToken();

        $response = $this->startWithUnreachableSelf($token);

        $response->assertStatus(422);
        $response->assertJsonPath('error_code', 'SELF_URL_UNREACHABLE');
        $response->assertJsonPath('message', config('lead.self_url_unreachable_message'));
        $response->assertJsonPath('inquiry.message', config('lead.comparison_inquiry.lead.self_unreachable_message'));
        $response->assertJsonPath('inquiry.button_label', 'お問い合わせ（3〜5社の比較をお送りします）');
        $response->assertJsonPath('inquiry.done_message', config('lead.comparison_inquiry.lead.done_message'));
        // 依頼EB: サイトごとの結果(御社 ✕、競合URLの入力があるので競合 －)。依頼EC: 「別のURLで診断する」は渡さない。
        $this->assertArrayNotHasKey('retry_button_label', (array) $response->json('inquiry'));
        $this->assertStringContainsString('セキュリティ等の設定により', (string) $response->json('inquiry.message'));
        $this->assertStringContainsString('ご利用回数に含まれておりません', (string) $response->json('inquiry.message'));
        $this->assertSame([
            ['site' => 'self', 'label' => '御社サイト', 'status' => 'blocked', 'text' => 'アクセスが制限されていて、読み取れませんでした'],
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
            ['site' => 'self', 'label' => '御社サイト', 'status' => 'blocked', 'text' => 'アクセスが制限されていて、読み取れませんでした'],
        ], $response->json('site_rows'));
    }

    public function test_b_the_inquiry_sends_one_mail_per_recipient_once_and_keeps_the_counts(): void
    {
        Notification::fake();
        $token = $this->issueToken();
        $this->startWithUnreachableSelf($token);

        $first = $this->postJson("/api/lead/inquiries?token={$token}");
        $second = $this->postJson("/api/lead/inquiries?token={$token}");

        $first->assertOk()->assertJsonPath('data.already_requested', false);
        $second->assertOk()->assertJsonPath('data.already_requested', true);

        // 通知先2件に1回ずつ(何度押しても増えない)。
        Notification::assertSentOnDemandTimes(LeadComparisonInquiryNotification::class, 2);
        Notification::assertSentOnDemandTimes(LeadConsultationRequestedNotification::class, 0);

        Notification::assertSentOnDemand(LeadComparisonInquiryNotification::class, function (LeadComparisonInquiryNotification $n) {
            $lines = implode("\n", $this->mailLines($n));

            return $n->unreachableSide === 'self'
                && $n->analysisId === null
                && $n->adminUrl === null
                && str_contains($lines, '会社名: 株式会社サンプル')
                && str_contains($lines, 'ご担当者名: 山田太郎')
                && str_contains($lines, 'メールアドレス: lead@example.com')
                && str_contains($lines, '電話番号: 03-0000-0000')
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
        $this->assertSame(0, Analysis::count());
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
        $this->startWithUnreachableSelf($token);
        Log::spy();

        $this->postJson("/api/lead/inquiries?token={$token}")->assertOk();

        Log::shouldHaveReceived('info')->withArgs(function (string $message, array $context = []) {
            $flat = json_encode($context, JSON_UNESCAPED_UNICODE);

            return $message === 'Lead comparison inquiry sent'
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

    public function test_c_the_competitor_notice_carries_the_inquiry_texts_from_config(): void
    {
        Queue::fake();
        Notification::fake();
        $token = $this->issueToken();
        [$analysis] = $this->blockedCompetitorAnalysis($token);

        $response = $this->getJson("/api/lead/analyses/{$analysis->id}/results?token={$token}");

        $response->assertOk();
        $response->assertJsonPath('data.competitor_notice.code', 'competitor_access_blocked');
        $response->assertJsonPath('data.competitor_notice.can_retry', true);
        $response->assertJsonPath('data.competitor_notice.inquiry.message', config('lead.comparison_inquiry.lead.competitor_unreachable_message'));
        $response->assertJsonPath('data.competitor_notice.inquiry.button_label', 'お問い合わせ（3〜5社の比較をお送りします）');
        // 「別のURLで診断する」の文言は渡さない(C は従来どおり画面の「別の競合サイトで、もう一度診断する」)。
        $this->assertArrayNotHasKey('retry_button_label', (array) $response->json('data.competitor_notice.inquiry'));
        // 依頼EB: 短い案内と、サイトごとの結果(御社 ✓、競合 ✕)
        $response->assertJsonPath('data.competitor_notice.message', '御社サイトの診断結果はPDFでご覧いただけます。この診断はご利用回数に含めておりません。');
        $response->assertJsonPath('data.competitor_notice.inquiry.message', '競合サイトとの比較をご希望でしたら、担当者が3〜5社の比較をお作りしてお送りします。');
        $this->assertSame([
            ['site' => 'self', 'label' => '御社サイト', 'status' => 'ok', 'text' => '診断できました'],
            ['site' => 'competitor', 'label' => '競合サイト', 'status' => 'blocked', 'text' => 'アクセスが制限されていて、読み取れませんでした'],
        ], $response->json('data.competitor_notice.site_rows'));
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

    public function test_after_a_b_inquiry_a_later_c_inquiry_does_not_send_a_second_mail(): void
    {
        Notification::fake();
        $token = $this->issueToken();
        $this->startWithUnreachableSelf($token);
        $this->postJson("/api/lead/inquiries?token={$token}")->assertOk();
        [$analysis] = $this->blockedCompetitorAnalysis($token);

        $this->postJson("/api/lead/analyses/{$analysis->id}/consultation?token={$token}")
            ->assertOk()->assertJsonPath('data.already_requested', true);

        Notification::assertSentOnDemandTimes(LeadComparisonInquiryNotification::class, 2);
    }
}
