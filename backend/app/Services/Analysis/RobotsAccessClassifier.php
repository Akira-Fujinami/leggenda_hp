<?php

namespace App\Services\Analysis;

use App\Enums\PageType;
use App\Models\AnalysisCrawledPage;
use App\Models\AnalysisPage;
use App\Models\WebsiteAnalysis;

/**
 * 依頼DR: robots.txt が読めず巡回しなかった(crawl_finished_reason=robots_txt_unavailable)ときの、読めなかった理由。
 * 保存済みの robots.txt の取得結果(analysis_pages の page_type=robots の http_status)だけを見る(通信しない)。
 *
 *  - blocked:      401・403・429。相手のサーバーが、このシステムからのアクセスを拒否している(ボット対策など)。URLを変えても解消しない
 *  - server_error: 5xx。相手のサーバーの一時的な不調の可能性がある
 *  - unreachable:  取得結果が無い(時間切れ・接続の失敗など)
 *  - null:         robots.txt が理由で巡回を止めていない
 *
 * 依頼DT: robots.txt を 401・403 で拒否されても巡回するようにした(CrawlPolicyResolver)。巡回中にページ自体を拒否されて
 * 1ページも取れずに止まった(crawl_finished_reason=blocked_by_server)ときも blocked とする。
 *
 * 依頼DZ: 終了理由に関係なく、入力したページ(analysis_pages の homepage。無ければ recruit)そのものが 401・403・429 で、
 * 取得済みのページが1件も無いときも blocked とする(状態コードは入力ページのもの)。
 */
class RobotsAccessClassifier
{
    public const BLOCKED = 'blocked';

    public const SERVER_ERROR = 'server_error';

    public const UNREACHABLE = 'unreachable';

    /**
     * @return array{class: ?string, http_status: ?int}
     */
    public function classify(WebsiteAnalysis $websiteAnalysis): array
    {
        // 依頼DT: robots.txt を拒否されても巡回するようにしたため、巡回中にページ自体を拒否されて、
        // 1ページも取れずに止まったときも「拒否していた」と扱う(状態コードは、拒否されたページのもの)。
        if ($websiteAnalysis->crawl_finished_reason === 'blocked_by_server') {
            $fetched = AnalysisCrawledPage::query()->where('website_analysis_id', $websiteAnalysis->id)->where('status', AnalysisCrawledPage::STATUS_FETCHED)->exists();
            if ($fetched) {
                return ['class' => null, 'http_status' => null];
            }
            $status = AnalysisCrawledPage::query()->where('website_analysis_id', $websiteAnalysis->id)->whereNotNull('http_status')->orderByDesc('id')->value('http_status');

            return ['class' => self::BLOCKED, 'http_status' => $status === null ? null : (int) $status];
        }

        // 依頼DZ: 終了理由に関係なく、入力したページ(homepage。無ければ recruit)そのものが 401・403・429 で、
        // 取得済みのページが1件も無ければ「拒否していた」とする(本番: 競合の入力ページが Akamai のボット対策で 403、
        // 拒否の画面にリンクが無いため終了理由は no_seed_urls_found になり、従来は拒否と判定できなかった)。
        // 巡回で1ページでも取れたサイトは、従来どおりの判定にする。
        $inputPageStatus = $this->inputPageStatus($websiteAnalysis);
        if ($inputPageStatus !== null
            && in_array($inputPageStatus, $this->blockedStatuses(), true)
            && ! AnalysisCrawledPage::query()->where('website_analysis_id', $websiteAnalysis->id)->where('status', AnalysisCrawledPage::STATUS_FETCHED)->exists()) {
            return ['class' => self::BLOCKED, 'http_status' => $inputPageStatus];
        }

        if ($websiteAnalysis->crawl_finished_reason !== 'robots_txt_unavailable') {
            return ['class' => null, 'http_status' => null];
        }

        $status = AnalysisPage::query()
            ->where('website_analysis_id', $websiteAnalysis->id)
            ->where('page_type', PageType::Robots)
            ->value('http_status');
        $status = $status === null ? null : (int) $status;

        $class = match (true) {
            $status === null => self::UNREACHABLE,
            in_array($status, $this->blockedStatuses(), true) => self::BLOCKED,
            $status >= 500 => self::SERVER_ERROR,
            default => self::UNREACHABLE,
        };

        return ['class' => $class, 'http_status' => $status];
    }

    public function isBlocked(WebsiteAnalysis $websiteAnalysis): bool
    {
        return $this->classify($websiteAnalysis)['class'] === self::BLOCKED;
    }

    /**
     * 依頼DZ: 入力したページ(homepage。無ければ recruit)そのものが 401・403・429 で拒否されていたときの状態コード。
     * それ以外(取れた・別の理由で取れなかった・入力ページの記録が無い)は null。管理画面のヒントの出し分けに使う。
     */
    public function inputPageBlockedStatus(WebsiteAnalysis $websiteAnalysis): ?int
    {
        $status = $this->inputPageStatus($websiteAnalysis);
        if ($status === null || ! in_array($status, $this->blockedStatuses(), true)) {
            return null;
        }

        return $this->classify($websiteAnalysis)['class'] === self::BLOCKED ? $status : null;
    }

    /**
     * 入力したページ(analysis_pages の homepage。無ければ recruit)の HTTP の状態コード。記録が無ければ null。
     */
    private function inputPageStatus(WebsiteAnalysis $websiteAnalysis): ?int
    {
        foreach ([PageType::Homepage, PageType::Recruit] as $type) {
            $page = AnalysisPage::query()
                ->where('website_analysis_id', $websiteAnalysis->id)
                ->where('page_type', $type)
                ->first(['id', 'http_status']);
            // 状態コードの記録が無い(取得そのものが失敗した)ときは、次の候補(recruit)を見る。
            if ($page !== null && $page->http_status !== null) {
                return (int) $page->http_status;
            }
        }

        return null;
    }

    /**
     * @return list<int>
     */
    private function blockedStatuses(): array
    {
        return array_map('intval', (array) config('crawl_diagnostics.robots_blocked_statuses', [401, 403, 429]));
    }
}
