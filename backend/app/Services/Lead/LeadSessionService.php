<?php

namespace App\Services\Lead;

use App\Enums\AnalysisStatus;
use App\Models\Analysis;
use App\Models\LeadSession;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * リード獲得フォームの受付・ワンタイムトークンの発行/検証・分析実行回数の
 * 管理を担う。lead_sessionsは既存のUser/Sanctum認証とは完全に独立しており、
 * ここで扱うLeadSessionの属性(会社名・氏名・メール・電話番号)は個人情報のため
 * ログ・例外メッセージへ出力しないこと。
 */
class LeadSessionService
{
    /**
     * @param  array{company_name: string, contact_name: string, email: string, phone?: ?string, industry?: ?string, employee_range?: ?string}  $data
     * @return array{session: LeadSession, token: string}
     */
    public function createOrReuse(array $data): array
    {
        $existing = LeadSession::query()
            ->where('email', $data['email'])
            ->where('expires_at', '>', now())
            ->orderByDesc('created_at')
            ->first();

        $token = $this->generateToken();

        if ($existing !== null) {
            // 再訪を歓迎しつつ、analyses_used(実行回数の消費)はそのまま
            // 引き継ぐ ―― フォーム再送信だけで実行回数の上限を回避できて
            // しまわないようにするため。トークンは新しいものへ差し替え、
            // 有効期限も現在時刻基準で延長する(古いリンクは失効する)。
            $existing->update([
                'company_name' => $data['company_name'],
                'contact_name' => $data['contact_name'],
                'phone' => $data['phone'] ?? $existing->phone,
                'industry' => $data['industry'] ?? $existing->industry,
                'employee_range' => $data['employee_range'] ?? $existing->employee_range,
                'token_hash' => $this->hashToken($token),
                'expires_at' => now()->addDays((int) config('lead.token_expiry_days')),
            ]);

            return ['session' => $existing->fresh(), 'token' => $token];
        }

        $session = LeadSession::query()->create([
            'company_name' => $data['company_name'],
            'contact_name' => $data['contact_name'],
            'email' => $data['email'],
            'phone' => $data['phone'] ?? null,
            'industry' => $data['industry'] ?? null,
            'employee_range' => $data['employee_range'] ?? null,
            'token_hash' => $this->hashToken($token),
            'expires_at' => now()->addDays((int) config('lead.token_expiry_days')),
            'analyses_used' => 0,
        ]);

        return ['session' => $session, 'token' => $token];
    }

    /**
     * 画面には「有効期限が切れています」等の理由の書き分けを一切出さない
     * (トークンの存在有無を推測されるとセキュリティ上望ましくないため)が、
     * サーバーログ側では「該当なし」と「期限切れ」を区別して記録する ――
     * リードから「開けない」と連絡が来た際に原因を切り分けられるようにする
     * ため(2026-07-29の実運用インシデントへの対応)。トークン値そのものは
     * 記録しない。
     */
    public function findValidByToken(string $plainToken): ?LeadSession
    {
        $session = LeadSession::query()->where('token_hash', $this->hashToken($plainToken))->first();

        if ($session === null) {
            Log::info('Lead token validation failed: not found');

            return null;
        }

        if ($session->isExpired()) {
            Log::info('Lead token validation failed: expired', ['lead_session_id' => $session->id]);

            return null;
        }

        return $session;
    }

    public function canStartAnalysis(LeadSession $session): bool
    {
        return $session->analyses_used < (int) config('lead.max_analyses_per_token');
    }

    public function recordAnalysisStarted(LeadSession $session): void
    {
        $session->increment('analyses_used');
    }

    /**
     * 2026-08-24追加: 「成果を受け取った回数」(analyses_used)とは別の、
     * 「試行した回数」(成否を問わない)の上限判定。ブランド・ホイールが
     * error/insufficient_input/matched=0で終端した場合はanalyses_usedが
     * 消費されないため、canStartAnalysis()だけでは同一トークンからの
     * 無制限リトライを止められない(白紙レポート防止に伴う副作用への対策、
     * 依頼者指定)。
     */
    public function hasExceededMaxAttempts(LeadSession $session): bool
    {
        return $session->attempts_used >= (int) config('lead.max_attempts_per_token');
    }

    /**
     * SELF_URL_UNREACHABLE(#B-1)で診断そのものを開始しなかった場合は
     * 呼ばない ―― 既にリードへ「この診断はご利用回数に含まれておりません」と
     * 明示している経路のため、試行回数にも数えない。
     */
    public function recordAnalysisAttempted(LeadSession $session): void
    {
        $session->increment('attempts_used');
    }

    /**
     * この同一トークン(LeadSession)に紐づく診断が既に実行中(未終端状態)かどうか。
     * 診断回数の消費(recordAnalysisStarted())を開始直後ではなく後段
     * (自社サイトの本文取得成功時点)へ遅らせると、消費されるまでの間は
     * canStartAnalysis()が通り続けてしまう ―― この間に同一トークンで二重に
     * 診断が受け付けられることを防ぐための、消費タイミングとは独立したガード。
     * isCongested()(全体の同時実行数)とは別の観点(トークン単位)のため、
     * 呼び出し元(LeadAnalysisController::store())で両方チェックする。
     *
     * 2026-08-22追加: Worker停止・OOM・例外で終端処理に到達できず、statusが
     * Pending/Queued/Runningのまま残った「停止した」Analysisは対象から除外する
     * (config('lead.stale_analysis_after_minutes')、既定30分、Analysis.created_at
     * 基準)。除外しないと、そのリードは永久に409でブロックされ続ける
     * (依頼者指摘、B-4のリセットではanalyses_used自体が0のため復旧できない)。
     * 閾値の根拠はconfig/lead.phpのコメント参照。
     */
    public function hasAnalysisInProgress(LeadSession $session): bool
    {
        return Analysis::query()
            ->whereHas('project', fn ($q) => $q->where('lead_session_id', $session->id))
            ->whereIn('status', [AnalysisStatus::Pending, AnalysisStatus::Queued, AnalysisStatus::Running])
            ->where('created_at', '>=', now()->subMinutes((int) config('lead.stale_analysis_after_minutes')))
            ->exists();
    }

    /**
     * 相談リクエストの二重送信を防ぐ。同時押下・多重リクエストに対しても
     * 安全なよう、「consultation_requested_atがまだnullの行だけを更新する」
     * という条件付きUPDATEで一度だけ勝者を決める(read-then-writeのGET-CHECK-SET
     * だと競合が起こり得るため使わない)。
     *
     * @return bool  このリクエストが実際に更新した(=通知を送るべき)場合はtrue。
     *               既に送信済み(他のリクエストが先に更新した場合を含む)はfalse。
     */
    public function recordConsultationRequested(LeadSession $session): bool
    {
        $updated = LeadSession::query()
            ->where('id', $session->id)
            ->whereNull('consultation_requested_at')
            ->update(['consultation_requested_at' => now()]);

        return $updated > 0;
    }

    /**
     * 依頼DY: 自社サイトが読めなかった(SELF_URL_UNREACHABLE)ときの入力と状態コードを、このリードのセッションに残す
     * (最後の1回分だけ)。診断は作らないので、あとで「お問い合わせ」が押されたときに社内へのメールへ載せる材料はここだけ。
     * 回数(analyses_used・attempts_used)には触れない。
     */
    public function recordSelfUrlUnreachable(LeadSession $session, string $selfUrl, ?string $competitorUrl, ?int $httpStatus): void
    {
        LeadSession::query()->whereKey($session->id)->update([
            'self_url_unreachable_context' => json_encode([
                'self_url' => $selfUrl,
                'competitor_url' => $competitorUrl === '' ? null : $competitorUrl,
                'http_status' => $httpStatus,
                'recorded_at' => now()->toIso8601String(),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    }

    /**
     * リードのProject/Website/Analysisは既存のuser_id必須(FK制約)を満たす
     * ため、社内ユーザーとは別の固定sentinelユーザーが所有する。ログイン
     * 手段は付与しない(ランダムなハッシュ化パスワードのみ設定し、実際に
     * 使われることはない)。既存のProjectPolicy等はuser_id一致のみを見る
     * ため変更不要 ―― 社内ユーザーの一覧はこのsentinelユーザーのidと
     * 一致しない限り自然にリードのデータを含まない。
     */
    public function sentinelUser(): User
    {
        return User::query()->firstOrCreate(
            ['email' => 'lead-service@internal.invalid'],
            ['name' => 'Lead Self-Diagnosis (System)', 'password' => Hash::make(Str::random(64))],
        );
    }

    private function generateToken(): string
    {
        return Str::random(64);
    }

    private function hashToken(string $plainToken): string
    {
        return hash('sha256', $plainToken);
    }
}
