<?php

namespace App\Services\Admin;

use App\Models\AnalysisCrawledPage;
use App\Models\WebsiteAnalysis;
use App\Services\Report\AdminComparisonSiteHierarchyBuilder;

/**
 * 依頼BU(2026-09-11): 診断詳細画面の「サイトごとの巡回実績」向けに、
 * analysis_crawled_pages(依頼C以降の巡回フロンティア)を集計する。
 * 巡回のロジック自体(CrawlWebsiteJob/CrawlWebsitePageJob/
 * RenderCrawledPageJob)には一切手を入れず、既に保存されている実績を
 * 読むだけ(依頼者指定の範囲)。
 *
 * crawl_site=falseの診断や、巡回未実施の診断ではanalysis_crawled_pagesに
 * 行が無い ―― その場合はhasCrawlData=falseとして返し、呼び出し側
 * (blade)が「巡回していません」の表示に倒せるようにする。
 *
 * 依頼CC-3②(2026-09-25): 本番で、巡回50件中47件が起点URL(採用ページ)の
 * 外(許可ホストがホスト単位のため、同じホストのIR・ニュース等へ自由に
 * 漏れ出していた)だったことが、営業資料(CB-3の階層図)を出すまで誰も
 * 気づけなかった(依頼者指摘)。「起点URL配下の取得件数」をこの表に足し、
 * 資料を出す前に気づけるようにする。起点の解決・ホスト/パス一致判定は
 * AdminComparisonSiteHierarchyBuilder(CB-3の階層図と同じロジック)を
 * そのまま使い、ここで別の判定を作らない。既存の表示・警告・終了理由・
 * 閾値は変更しない(依頼者指定、足すだけ)。
 */
class CrawlDiagnosticsService
{
    public function __construct(
        private readonly AdminComparisonSiteHierarchyBuilder $hierarchyBuilder,
    ) {}

    /**
     * @param  bool  $crawlSiteEnabled  依頼BV-3: 親Analysis.crawl_siteの値。
     *                                  「巡回0件」が機能自体を使っていない
     *                                  (crawl_site=false、多数派)ことによる
     *                                  ものか、機能を使ったのにこのサイト
     *                                  だけ巡回が始まらなかったか(LINEヤフー
     *                                  の実例)を見分けるために必要。
     */
    public function summarize(WebsiteAnalysis $websiteAnalysis, bool $crawlSiteEnabled): array
    {
        $pages = AnalysisCrawledPage::query()->where('website_analysis_id', $websiteAnalysis->id);

        $counts = (clone $pages)->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status');

        $fetchedCount = (int) ($counts[AnalysisCrawledPage::STATUS_FETCHED] ?? 0);
        $failedCount = (int) ($counts[AnalysisCrawledPage::STATUS_FAILED] ?? 0);
        $pendingCount = (int) ($counts[AnalysisCrawledPage::STATUS_PENDING] ?? 0);

        $hasCrawlData = ((int) (clone $pages)->count()) > 0;

        $renderedCount = (int) (clone $pages)->whereNotNull('rendered_html_path')->count();

        $reason = $websiteAnalysis->crawl_finished_reason;
        $reasonLabels = (array) config('crawl_diagnostics.finished_reason_labels', []);
        $reasonLabel = $reason !== null && array_key_exists($reason, $reasonLabels)
            ? $reasonLabels[$reason]
            : (string) config('crawl_diagnostics.unknown_finished_reason_label', '不明');

        $durationSeconds = null;
        if ($websiteAnalysis->crawl_finished_at !== null) {
            $startedAt = (clone $pages)->min('created_at');
            if ($startedAt !== null) {
                $durationSeconds = $websiteAnalysis->crawl_finished_at->diffInSeconds($startedAt, absolute: true);
            }
        }

        $failedUrlLimit = (int) config('crawl_diagnostics.failed_url_display_limit', 10);
        $failedUrlsQuery = (clone $pages)
            ->where('status', AnalysisCrawledPage::STATUS_FAILED)
            ->orderBy('id');
        $failedUrls = (clone $failedUrlsQuery)
            ->limit($failedUrlLimit)
            ->get(['url', 'http_status'])
            ->map(fn (AnalysisCrawledPage $page) => [
                'url' => $page->url,
                'http_status' => $page->http_status,
            ])
            ->all();
        $failedUrlsOverflowCount = max(0, $failedCount - count($failedUrls));

        // 依頼BV-2: candidateCountがnull(依頼BV適用前の既存データ、または
        // finalizeCrawl()に未到達=巡回自体が始まっていない)の場合は
        // 「候補あり/成功0」の判定ができない ―― 区別できないものを異常
        // 扱いしない。
        $candidateCount = $websiteAnalysis->render_candidate_count;

        // 依頼CC-3②: 起点URL(採用ページ)配下の取得件数。巡回0件のサイトで
        // 計算しても意味が無い(常に0/0になる)ため、hasCrawlDataのときだけ
        // 計算する。
        $originScope = $hasCrawlData ? $this->hierarchyBuilder->countWithinOrigin($websiteAnalysis) : null;

        return [
            'has_crawl_data' => $hasCrawlData,
            'fetched_count' => $fetchedCount,
            'failed_count' => $failedCount,
            'pending_count' => $pendingCount,
            'rendered_count' => $renderedCount,
            'render_candidate_count' => $candidateCount,
            'excluded_counts' => [
                'by_pattern' => (int) ($counts[AnalysisCrawledPage::STATUS_EXCLUDED_BY_PATTERN] ?? 0),
                'by_robots' => (int) ($counts[AnalysisCrawledPage::STATUS_EXCLUDED_BY_ROBOTS] ?? 0),
                'by_scope' => (int) ($counts[AnalysisCrawledPage::STATUS_EXCLUDED_BY_SCOPE] ?? 0),
                'by_track' => (int) ($counts[AnalysisCrawledPage::STATUS_EXCLUDED_BY_TRACK] ?? 0),
            ],
            'finished_reason' => $reason,
            'finished_reason_label' => $reasonLabel,
            'finished_at' => $websiteAnalysis->crawl_finished_at,
            'duration_seconds' => $durationSeconds,
            'failed_urls' => $failedUrls,
            'failed_urls_overflow_count' => $failedUrlsOverflowCount,
            // 依頼CC-3②: origin_scopeはhasCrawlData=falseのときnull ――
            // blade側は「巡回していません。」の1行(colspan)に倒すため、
            // この列自体を描画しない。
            'origin_scope' => $originScope,
            'warnings' => $this->warnings($hasCrawlData, $reason, $fetchedCount, $failedCount, $candidateCount, $renderedCount, $originScope),
            // 依頼BV-3(この依頼の主目的): BU-3の3条件より一段重い、独立した
            // 警告。crawl_site=trueなのにこのサイトだけ巡回が1ページも
            // 行われなかった場合にのみ出す ―― crawl_site=false(機能自体を
            // 使っていない、多数派)では出さない(誤って大量に警告扱い
            // しないため)。
            'critical_warning' => ($crawlSiteEnabled && ! $hasCrawlData)
                ? [
                    'key' => 'crawl_not_started',
                    'message' => (string) config('crawl_diagnostics.crawl_not_started_message', ''),
                    // 依頼CA-3: 理由ごとの「次にすべきこと」一文。理由が
                    // null(既存データ)や未知の値の場合はnull ―― blade側は
                    // nullのとき何も足さない(既存の一文だけを出す)。
                    'reason_hint' => $this->reasonHint($websiteAnalysis, $reason),
                ]
                : null,
        ];
    }

    /**
     * 依頼CA-3: 終了理由ごとの「次にすべきこと」。依頼DR: robots.txt が読めなかったときは、読めなかった理由(状態コード)ごとに出し分ける。
     */
    private function reasonHint(WebsiteAnalysis $websiteAnalysis, ?string $reason): ?string
    {
        if ($reason === null) {
            return null;
        }
        // 依頼DZ: 入力したページそのものを拒否されていたときは、終了理由(no_seed_urls_found など)の一文ではなく、拒否の一文を出す
        // (「親ドメイン側のURLで試すと…」のような、解消しない助言を出さないため)。blocked_by_server は従来の一文のまま。
        if ($reason !== 'blocked_by_server') {
            $inputBlocked = app(\App\Services\Analysis\RobotsAccessClassifier::class)->inputPageBlockedStatus($websiteAnalysis);
            $inputHint = config('crawl_diagnostics.input_page_blocked_hint');
            if ($inputBlocked !== null && is_string($inputHint) && $inputHint !== '') {
                return sprintf($inputHint, $inputBlocked);
            }
        }
        if ($reason === 'robots_txt_unavailable') {
            $robots = app(\App\Services\Analysis\RobotsAccessClassifier::class)->classify($websiteAnalysis);
            // 状態コードが分からない(取得の結果が無い)ときは、従来の一文のまま。
            $hint = $robots['http_status'] !== null ? (((array) config('crawl_diagnostics.robots_txt_unavailable_hints', []))[$robots['class']] ?? null) : null;
            if (is_string($hint)) {
                return sprintf($hint, $robots['http_status'] ?? '-');
            }
        }

        return ((array) config('crawl_diagnostics.crawl_not_started_reason_hints', []))[$reason] ?? null;
    }

    /**
     * 依頼BU-3/BV-2: 「この数字を疑うべき」条件のうち満たすものだけを
     * 返す。閾値・一文はすべてconfigから出す(直書きしない、依頼者指定)。
     * 巡回自体を行っていない診断(hasCrawlData=false、crawl_site=falseや
     * 既存データ)は、比較対象の実績が無いため警告そのものを出さない
     * (fetchedCount=0が常にlow_fetched_page_countの閾値を下回ってしまい、
     * 巡回していないだけのサイトを誤って警告扱いしてしまうのを防ぐ ――
     * この場合はcritical_warning側で一段重く扱う)。
     *
     * @param  array{origin_url: ?string, total_fetched: int, within_origin: int}|null  $originScope
     * @return list<array{key: string, message: string}>
     */
    private function warnings(bool $hasCrawlData, ?string $reason, int $fetchedCount, int $failedCount, ?int $candidateCount, int $renderedCount, ?array $originScope): array
    {
        if (! $hasCrawlData) {
            return [];
        }

        $warnings = [];
        $messages = (array) config('crawl_diagnostics.warning_messages', []);

        $lowFetchedThreshold = (int) config('crawl_diagnostics.low_fetched_page_count_threshold', 10);
        if ($fetchedCount < $lowFetchedThreshold) {
            $warnings[] = ['key' => 'low_fetched_page_count', 'message' => $messages['low_fetched_page_count'] ?? ''];
        }

        if ($reason === 'total_timeout') {
            $warnings[] = ['key' => 'total_timeout', 'message' => $messages['total_timeout'] ?? ''];
        }

        $attempted = $fetchedCount + $failedCount;
        $highFailureRateThreshold = (float) config('crawl_diagnostics.high_failure_rate_threshold', 0.3);
        if ($attempted > 0 && ($failedCount / $attempted) >= $highFailureRateThreshold) {
            $warnings[] = ['key' => 'high_failure_rate', 'message' => $messages['high_failure_rate'] ?? ''];
        }

        // 依頼BV-2: 候補はあった(N>0)のに1枚も成功しなかった(renderedCount
        // ===0)場合のみ警告する。候補0件(静的HTMLで足りていた、正常)や、
        // candidateCount===null(依頼BV適用前の既存データ)は対象外。
        if ($candidateCount !== null && $candidateCount > 0 && $renderedCount === 0) {
            $warnings[] = ['key' => 'rendering_failed', 'message' => $messages['rendering_failed'] ?? ''];
        }

        // 依頼CC-3②(この依頼の主目的): 起点URL(採用ページ)配下の取得件数が
        // 少ない場合に警告する。少数サンプル(取得件数がlow_fetched_
        // page_count_threshold未満)では比率が意味を持たないため、既存の
        // low_fetched_page_count_thresholdをそのまま「最小件数」の判定にも
        // 流用する(新しい閾値を増やさない)。分母はorigin_scope側の
        // total_fetched(AdminComparisonSiteHierarchyBuilderが数えた値)を
        // 使う ―― このメソッドの$fetchedCountと同じ集計だが、比率の分子
        // (within_origin)と同じ計算元に揃えるため。
        if ($originScope !== null && $originScope['total_fetched'] >= $lowFetchedThreshold) {
            $ratioThreshold = (float) config('crawl_diagnostics.origin_scope_ratio_warning_threshold', 0.3);
            if (($originScope['within_origin'] / $originScope['total_fetched']) < $ratioThreshold) {
                $warnings[] = ['key' => 'low_origin_scope_ratio', 'message' => $messages['low_origin_scope_ratio'] ?? ''];
            }
        }

        return $warnings;
    }
}
