<?php

namespace App\Services\Lead;

use App\Models\Analysis;
use App\Models\LeadSession;
use App\Services\Analysis\RobotsAccessClassifier;
use Illuminate\Support\Facades\Log;

/**
 * 依頼DR: リードのセルフ診断で、競合サイトが「このシステムからのアクセスを拒否していた」(robots.txt の取得が 401・403・429)ため
 * 比較できなかったときの扱い。
 *  - 診断の回数を消費しない(消費済みなら1回戻す)。お客様は、別の競合サイトでもう一度診断できる
 *  - 結果の画面・レポートの表紙に、理由を出す(文言は config)
 * 通信しない(保存済みの取得結果だけを見る)。
 */
class CompetitorAccessService
{
    public function __construct(private readonly RobotsAccessClassifier $robots) {}


    public function competitorBlocked(Analysis $analysis): bool
    {
        if ($analysis->project?->lead_session_id === null) {
            return false;
        }
        $analysis->loadMissing('websiteAnalyses.website');
        $competitor = $analysis->websiteAnalyses->first(fn ($wa) => ! (bool) $wa->website?->is_primary);

        return $competitor !== null && $this->robots->isBlocked($competitor);
    }

    /**
     * 競合が拒否していたときは、消費した診断の回数を1回戻す(二重には戻さない)。戻したら true。
     */
    public function refundIfCompetitorBlocked(Analysis $analysis): bool
    {
        $analysis->loadMissing('project');
        if (! $this->competitorBlocked($analysis)) {
            return false;
        }

        $updated = Analysis::query()->whereKey($analysis->id)->whereNotNull('lead_quota_consumed_at')->update(['lead_quota_consumed_at' => null]);
        if ($updated === 0) {
            return false;
        }

        LeadSession::query()->whereKey($analysis->project->lead_session_id)->where('analyses_used', '>', 0)->decrement('analyses_used');
        Log::info('Lead analysis quota refunded: competitor blocked the crawler', ['analysis_id' => $analysis->id]);

        return true;
    }

    /**
     * 依頼DY・EE: 競合サイトが読めなかったときの、社内へのお問い合わせメールの材料。
     *
     * @return array{self_url: string, competitor_url: ?string, unreachable_side: 'competitor', http_status: ?int, analysis_id: int, admin_url: string}
     */
    public function inquiryContext(Analysis $analysis): array
    {
        $analysis->loadMissing('websiteAnalyses.website');
        $self = $analysis->websiteAnalyses->first(fn ($wa) => (bool) $wa->website?->is_primary);
        $rival = $analysis->websiteAnalyses->first(fn ($wa) => ! (bool) $wa->website?->is_primary);

        return [
            'self_url' => (string) $self?->website?->url,
            'competitor_url' => $rival?->website?->url,
            'unreachable_side' => 'competitor',
            'http_status' => $rival !== null ? $this->robots->classify($rival)['http_status'] : null,
            'analysis_id' => $analysis->id,
            'admin_url' => route('admin.analyses.show', $analysis->id),
        ];
    }

    /**
     * 依頼EE: 競合が読めなかったと確定した診断について、担当者へ自動で通知する(お客様の画面にボタンが無いため)。
     * 診断が終わった時点(FinalizeAnalysisJob)で1回だけ呼ぶ ―― お客様が結果画面を開くかどうかに左右されないため、これが最も確実。
     * 1つの LeadSession につき1回だけ(B・相談リクエストと同じ consultation_requested_at の条件付き更新)。
     * 失敗しても例外を外へ出さない。ログは ID だけ。通知本体は notifications キューで送られる。
     */
    public function notifyStaffIfCompetitorBlocked(Analysis $analysis): bool
    {
        try {
            $analysis->loadMissing('project');
            if (! $this->competitorBlocked($analysis)) {
                return false;
            }
            $leadSession = LeadSession::query()->find($analysis->project->lead_session_id);
            if ($leadSession === null) {
                return false;
            }

            $sessions = app(LeadSessionService::class);
            if (! $sessions->recordConsultationRequested($leadSession)) {
                return false;
            }

            app(LeadNotificationService::class)->notifyComparisonInquiry($leadSession, $this->inquiryContext($analysis) + ['source' => 'auto_competitor_unreachable']);
            Log::info('Lead competitor unreachable auto notification sent', ['lead_session_id' => $leadSession->id, 'analysis_id' => $analysis->id]);

            return true;
        } catch (\Throwable $e) {
            report($e);
            Log::warning('Lead competitor unreachable auto notification failed', ['analysis_id' => $analysis->id]);

            return false;
        }
    }
}
