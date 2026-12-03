<?php

namespace Tests\Feature\Lead;

use App\Enums\AnalysisStatus;
use App\Enums\PageType;
use App\Models\Analysis;
use App\Models\AnalysisCrawledPage;
use App\Models\AnalysisPage;
use App\Models\LeadSession;
use App\Models\Project;
use App\Models\Website;
use App\Models\WebsiteAnalysis;
use App\Services\Admin\CrawlDiagnosticsService;
use App\Services\Analysis\ComparisonMaterialBalanceService;
use App\Services\Analysis\RobotsAccessClassifier;
use App\Services\Lead\CompetitorAccessService;
use App\Services\Report\ReportViewModelBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * 依頼DZ: 競合の入力ページそのものが 401・403・429 で、1ページも取れなかったときも「アクセスを拒否していた」とする。
 * 本番(analysis_id=221)では、競合の homepage・recruit・robots・sitemap がすべて 403(ボット対策)、
 * 拒否の画面にリンクが無いため終了理由が no_seed_urls_found になり、C の画面が出なかった。
 */
class CompetitorInputPageBlockedTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    private LeadSession $session;

    private Analysis $analysis;

    private WebsiteAnalysis $self;

    private WebsiteAnalysis $rival;

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = $this->postJson('/api/lead/onboarding', [
            'company_name' => '株式会社サンプル',
            'contact_name' => '山田太郎',
            'email' => 'lead@example.com',
            'privacy_policy_agreed' => true,
        ])->json('data.token');
        $this->session = LeadSession::firstOrFail();
        // 自社サイトの本文が取れた時点で回数を1回消費した状態(FinalizeAnalysisJob の戻しの前)。
        $this->session->forceFill(['analyses_used' => 1, 'attempts_used' => 1])->save();

        $project = Project::factory()->create(['lead_session_id' => $this->session->id]);
        $this->analysis = Analysis::factory()->for($project)->create([
            'status' => AnalysisStatus::Completed,
            'crawl_site' => true,
            'lead_quota_consumed_at' => now(),
        ]);
        $this->self = $this->site($project, 'https://self.example.co.jp/recruit/', true);
        $this->rival = $this->site($project, 'https://rival.example.co.jp/recruit/newgrad/', false);
        $this->fetched($this->self, 10);
        $this->rival->update(['crawl_finished_reason' => 'no_seed_urls_found', 'crawl_finished_at' => now()]);
    }

    private function site(Project $project, string $url, bool $primary): WebsiteAnalysis
    {
        return WebsiteAnalysis::factory()->create([
            'analysis_id' => $this->analysis->id,
            'website_id' => Website::factory()->for($project)->create(['is_primary' => $primary, 'url' => $url])->id,
        ]);
    }

    private function inputPages(WebsiteAnalysis $wa, int $status, bool $withRecruit = true): void
    {
        $url = (string) $wa->website->url;
        AnalysisPage::factory()->create(['website_analysis_id' => $wa->id, 'page_type' => PageType::Homepage, 'url' => $url, 'final_url' => $url, 'http_status' => $status]);
        if ($withRecruit) {
            AnalysisPage::factory()->create(['website_analysis_id' => $wa->id, 'page_type' => PageType::Recruit, 'url' => $url, 'final_url' => $url, 'http_status' => $status]);
        }
        AnalysisPage::factory()->create(['website_analysis_id' => $wa->id, 'page_type' => PageType::Robots, 'url' => 'https://rival.example.co.jp/robots.txt', 'http_status' => $status]);
    }

    private function fetched(WebsiteAnalysis $wa, int $count): void
    {
        $host = parse_url((string) $wa->website->url, PHP_URL_HOST);
        for ($i = 0; $i < $count; $i++) {
            $page = new AnalysisCrawledPage;
            $page->website_analysis_id = $wa->id;
            $page->url = "https://{$host}/recruit/p{$i}/";
            $page->final_url = $page->url;
            $page->depth = 1;
            $page->discovered_via = 'link';
            $page->status = AnalysisCrawledPage::STATUS_FETCHED;
            $page->save();
        }
    }

    public function test_an_input_page_refused_with_403_is_treated_as_blocked_and_the_c_flow_follows(): void
    {
        Queue::fake();
        Notification::fake();
        $this->inputPages($this->rival, 403);

        // 判定
        $this->assertSame(['class' => 'blocked', 'http_status' => 403], app(RobotsAccessClassifier::class)->classify($this->rival->fresh()));

        // 回数が戻る(二重には戻さない)
        $this->assertTrue(app(CompetitorAccessService::class)->refundIfCompetitorBlocked($this->analysis->fresh()));
        $this->assertSame(0, $this->session->fresh()->analyses_used);
        $this->assertFalse(app(CompetitorAccessService::class)->refundIfCompetitorBlocked($this->analysis->fresh()));

        // 比べる材料の注記(competitor_not_crawled)は出さない(C の案内に任せる)
        $this->assertNull(app(ComparisonMaterialBalanceService::class)->notice($this->analysis->fresh()));

        // 結果の画面: C の案内とお問い合わせ
        $response = $this->getJson("/api/lead/analyses/{$this->analysis->id}/results?token={$this->token}");
        $response->assertOk();
        $response->assertJsonPath('data.competitor_notice.code', 'competitor_access_blocked');
        $response->assertJsonPath('data.competitor_notice.can_retry', true);
        $response->assertJsonPath('data.competitor_notice.inquiry.button_label', 'お問い合わせ（3〜5社の比較をお送りします）');
        $response->assertJsonPath('data.comparison_notice', null);

        // 管理画面のヒント: 「親ドメイン側のURLで試すと…」ではなく、拒否の一文(状態コードつき)
        $hint = app(CrawlDiagnosticsService::class)->summarize($this->rival->fresh(), true)['critical_warning']['reason_hint'];
        $this->assertStringContainsString('アクセスを拒否しています', $hint);
        $this->assertStringContainsString('入力したページの取得でHTTP 403', $hint);

        // レポートの表紙の文
        $viewModel = app(ReportViewModelBuilder::class)->build($this->analysis->fresh(), $this->session->fresh());
        $this->assertSame(config('brand_wheel.cover_competitor_blocked_notice'), $viewModel->competitorCoverNotice);
    }

    public function test_when_there_is_no_homepage_row_the_recruit_page_is_used(): void
    {
        AnalysisPage::factory()->create(['website_analysis_id' => $this->rival->id, 'page_type' => PageType::Recruit, 'url' => 'https://rival.example.co.jp/recruit/newgrad/', 'http_status' => 429]);

        $this->assertSame(['class' => 'blocked', 'http_status' => 429], app(RobotsAccessClassifier::class)->classify($this->rival->fresh()));
    }

    public function test_an_input_page_that_returned_200_is_not_treated_as_blocked(): void
    {
        $this->inputPages($this->rival, 200);

        $this->assertNull(app(RobotsAccessClassifier::class)->classify($this->rival->fresh())['class']);
        $this->assertFalse(app(CompetitorAccessService::class)->refundIfCompetitorBlocked($this->analysis->fresh()));
        $this->assertSame(1, $this->session->fresh()->analyses_used);
        $this->assertSame('competitor_not_crawled', app(ComparisonMaterialBalanceService::class)->notice($this->analysis->fresh())['code']);
        $hint = app(CrawlDiagnosticsService::class)->summarize($this->rival->fresh(), true)['critical_warning']['reason_hint'];
        $this->assertSame(config('crawl_diagnostics.crawl_not_started_reason_hints.no_seed_urls_found'), $hint);
    }

    public function test_a_site_with_fetched_pages_is_not_treated_as_blocked_even_if_the_input_page_was_403(): void
    {
        $this->inputPages($this->rival, 403);
        $this->rival->update(['crawl_finished_reason' => 'max_pages']);
        $this->fetched($this->rival, 3);

        $this->assertNull(app(RobotsAccessClassifier::class)->classify($this->rival->fresh())['class']);
        $this->assertFalse(app(CompetitorAccessService::class)->refundIfCompetitorBlocked($this->analysis->fresh()));
        $this->assertSame(1, $this->session->fresh()->analyses_used);
    }

    public function test_an_input_page_that_failed_with_a_server_error_is_not_treated_as_blocked(): void
    {
        $this->inputPages($this->rival, 503);

        $this->assertNull(app(RobotsAccessClassifier::class)->classify($this->rival->fresh())['class']);
    }
}
