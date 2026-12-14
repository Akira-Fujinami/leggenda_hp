<?php

return [

    /*
    |--------------------------------------------------------------------------
    | リード向けセルフ診断機能の設定
    |--------------------------------------------------------------------------
    | 社内向けフル機能(config/analysis.php の max_websites_per_analysis 等)とは
    | 独立して管理する。ここを変更しても社内向け機能には一切影響しない。
    */

    // リード1件の診断に使えるサイト数上限(自社+競合1件)。
    // config('analysis.max_websites_per_analysis')(社内版5件)とは独立。
    'max_websites' => (int) env('LEAD_MAX_WEBSITES', 2),

    // ワンタイムトークンの有効期限(日数)。
    'token_expiry_days' => (int) env('LEAD_TOKEN_EXPIRY_DAYS', 7),

    // 1トークンあたりに許可する分析実行回数(成果を受け取った回数 ――
    // ブランド・ホイールがsuccessかつ1件以上マッチした場合のみ消費される。
    // LeadSession.analyses_used参照)。
    'max_analyses_per_token' => (int) env('LEAD_MAX_ANALYSES_PER_TOKEN', 1),

    // 2026-08-24追加: 1トークンあたりに許可する「試行」回数上限(成否を
    // 問わない、LeadSession.attempts_used参照)。ブランド・ホイールが
    // error/insufficient_input/matched=0で終端した場合はanalyses_usedが
    // 消費されないため、max_analyses_per_tokenだけでは同一トークンからの
    // 無制限リトライを止められない。この上限に達したら、成否によらず
    // お問い合わせフォームへ誘導する(LeadAnalysisController::store()参照)。
    // SELF_URL_UNREACHABLE(#B-1)はここでカウントしない。
    'max_attempts_per_token' => (int) env('LEAD_MAX_ATTEMPTS_PER_TOKEN', 5),

    // 同時に実行中(running)でよいリード分析の件数上限。超過時は
    // 「現在混み合っています」を返し、トークンの実行回数を消費しない。
    // Analyzerの同時実行数(ANALYZER_MAX_CONCURRENCY、既定1)を踏まえ、
    // 安易に引き上げないこと(OOM再発のリスクがある)。
    'max_concurrent_analyses' => (int) env('LEAD_MAX_CONCURRENT_ANALYSES', 1),

    // 2026-08-22追加: 停止した診断(Worker停止・OOM・例外で終端処理に到達
    // できず、Analysis.statusがPending/Queued/Runningのまま残ったもの)を、
    // hasAnalysisInProgress()(トークン単位の多重実行ガード)・isCongested()
    // (全体の同時実行数ガード)の両方で「対象外」とみなすまでの経過時間
    // (分、Analysis.created_at基準)。消費(analyses_used)をAnalysis開始時
    // ではなく自社サイトの本文取得成功時点へ遅らせたことで、停止した
    // Analysisが永久に居座ると、そのリードは409で、max_concurrent_analyses=1
    // の場合は全リードが503で、それぞれ無期限にブロックされ得るようになった
    // (依頼者指摘)。実測分布(#99、completed 平均108秒/最大127秒、
    // partial 平均411秒/最大801秒)の最大値(partial 801秒 ≒ 13.4分)に対し
    // 約2.25倍の安全マージンを取った値。「生きている低速な診断」を誤って
    // stale扱いする(=二重実行を許してしまう)ことの実害の方が、「stuckな
    // Analysisが最大30分居座る」ことの実害より大きいと判断し、安全側
    // (長め)に倒した。急ぎ復旧させたい場合は管理画面から手動で強制終了
    // できる(CompanyController::forceTerminateAnalysis())。
    'stale_analysis_after_minutes' => (int) env('LEAD_STALE_ANALYSIS_AFTER_MINUTES', 30),

    // リード分析ではLighthouseを省略する(2026-08-18、Phase 2の「省略しない」
    // 判断を再度撤回)。本番実測(#99): run_lighthouse/run_recruit_lighthouseの
    // 合計が1診断(自社+比較)あたり約106秒で、診断全体の平均108秒のほぼ全て
    // を占めていた。本番は全キュー(analysis/external-api/analysis-heavy/ai/
    // reports/notifications)を単一Workerが直列処理する構成のため、この間
    // AI分析・レポート生成も含め他の処理が全て待たされる。
    // 影響の裏取り(2026-08-18、実データ website_analysis_id=352で比較):
    // リード向けスコアが26→20点(45点満点)、カバー率88.7%→64.5%に低下し、
    // レポートの④観点(見やすさ・使いやすさ)の一文が「改善の余地があります」
    // (needs_improvement)から「確認をおすすめします」(needs_review)に変わる
    // ―― 画面(lead-results.tsx)は元々perspectives/scoreを表示していないため
    // 無影響だが、PDF/Wordレポートの文言・点数は変わる。この差分は許容する
    // 前提での変更(依頼者確認済み)。
    // 元に戻す場合はLEAD_SKIP_LIGHTHOUSE=falseを設定するだけでよい
    // (RunLighthouseJob/RunRecruitLighthouseJob自体は削除していない)。
    'skip_lighthouse' => (bool) env('LEAD_SKIP_LIGHTHOUSE', true),

    // リード分析ではスクリーンショット撮影を省略する。77指標のうち
    // スクリーンショット由来の指標は0件のため、採点への影響はない。
    // 社内向けフル機能は常にfalse相当(撮影する)のまま変わらない。
    'skip_screenshots' => (bool) env('LEAD_SKIP_SCREENSHOTS', true),

    // lead_sessions/その配下データの保持期間(日数)。有効期限切れから
    // この日数を過ぎたセッションを lead:purge-expired-sessions --execute で削除する。
    'retention_days_after_expiry' => (int) env('LEAD_RETENTION_DAYS_AFTER_EXPIRY', 180),

    // 自社URL到達性チェック(#B-1、LeadAnalysisController::store())専用の
    // タイムアウト秒数。同期処理(リードが送信ボタンを押したまま待つ)のため、
    // 本番の実取得(config('analysis.http.total_timeout_seconds')、既定20秒)
    // より短く設定する。超過した場合も現状どおり「通す」側へ倒すため
    // (保守的判定)、短くしても誤って診断をブロックすることはない。
    'self_url_reachability_check_timeout_seconds' => (int) env('LEAD_SELF_URL_REACHABILITY_CHECK_TIMEOUT_SECONDS', 6),

    // 依頼L-1(2026-08-25): リード診断でサイト全ページ巡回・条件付き
    // レンダリングを有効にするかどうか。既定false ―― envを設定しない限り
    // LeadAnalysisController::store()が作るAnalysisは従来どおり
    // crawl_site=false(トップページ・採用ページの2枚のみ)のままで、
    // 挙動は一切変わらない。true時、自社・競合の両方のWebsiteAnalysisが
    // 巡回対象になる(AnalysisPipeline::dispatchBrandWheelAnalysisIfDue()は
    // website_analysis_id単位で呼ばれ、is_primaryによる分岐が無いため
    // ―― 依頼L-2、自社のみを巡回する経路は存在しない)。問題が出た場合は
    // このenvをfalseに戻すだけで再デプロイ無しに切り戻せる。
    'crawl_site' => (bool) env('LEAD_CRAWL_SITE', false),

    // 診断開始通知・相談リクエスト通知の送信先。個人のメールアドレスではなく
    // 必ず共有の受信箱を指定すること ―― 通知本文にはリード自身のトークンを
    // 使った「診断結果を開く権限つきリンク」を含めるため、個人宛だと転送時に
    // 権限が漏れるリスクがある(2026-07-28の合意事項)。
    // 依頼DO: カンマ区切りで複数書ける(例: 共有の受信箱,担当者)。リードへのメールの返信先には先頭の1件だけを使うので、
    // 共有の受信箱を先頭に書くこと。
    'notification_to' => env('LEAD_NOTIFICATION_TO'),

    // 2026-08-24追加: 自社サイトの診断結果を提供できなかった
    // (LeadDiagnosisUnavailableStaffNotification)場合に、notification_to
    // (共有の受信箱、上記と同じ宛先)へ営業向け通知を送るかどうか。
    // 既定true。falseにすると通知だけを止め、レポート判定・診断回数消費の
    // 挙動には一切影響しない。
    'notify_staff_on_diagnosis_unavailable' => (bool) env('LEAD_NOTIFY_STAFF_ON_DIAGNOSIS_UNAVAILABLE', true),

    // 依頼DR: セルフ診断で、競合サイトがこのシステムからのアクセスを拒否していた(robots.txt の取得が 401・403・429)ときに、
    // 結果の画面に出す案内。この場合は診断の回数を消費しない(別の競合サイトでもう一度診断できる)。
    // 依頼EB: 何ができて何ができなかったかは「サイトごとの結果」(site_status)の2行で伝えるので、ここは短い案内だけにした。
    'competitor_blocked_notice' => '御社サイトの診断結果はPDFでご覧いただけます。',

    // 依頼EB: サイトが読めなかったとき(B・C)の画面の一番上に出す「サイトごとの結果」の行。
    'site_status' => [
        'self_label' => '御社サイト',
        'competitor_label' => '競合サイト',
        'ok' => '診断できました',
        // 依頼EE: B(御社サイトが読めない)・C(競合サイトが読めない)の両方でこの1つの文言(依頼ED の self_blocked はここへまとめた)。
        'blocked' => '制限されていて、読み取れませんでした',
        'not_diagnosed' => '診断していません',
    ],

    // 依頼DY: 自社サイトが読めなかった(401・403・429)ときに、診断の入力画面に出すメッセージ(診断は始めず、回数も使わない)。
    'self_url_unreachable_message' => 'このURLは読み取れませんでした。別のURLをお試しください。なお、この診断はご利用回数に含まれておりません。',

    // 依頼DY: サイトが読めなかったときの「お問い合わせ(3〜5社の比較をお送りします)」。
    // lead: お客様の画面に出す文言(API で画面へ渡す)。staff: 社内の通知先(notification_to)へ送るメールの文言。
    // お問い合わせは相談リクエストと同じ印(lead_sessions.consultation_requested_at)で、1人につき1回だけ社内へ送る。
    'comparison_inquiry' => [
        'lead' => [
            // B: 自社サイトが読めなかったとき。URL 入力フォームの代わりに専用の画面へ切り替え、サイトごとの結果の下に出す案内
            // (依頼EA・EB・EC。EA の見出しは EB で、「別のURLで診断する」ボタンは EC で無くした)。
            'self_unreachable_message' => '担当者が状況を確認のうえ、御社サイトおよび競合サイトのレポートを作成し、改めてお送りいたします。今しばらくお待ちくださいますようお願いいたします。',
            // C: 競合サイトが読めなかったとき、サイトごとの結果の下に出す案内(依頼EE でお問い合わせボタンは無くした)。
            'competitor_unreachable_message' => '担当者が状況を確認のうえ、御社サイトおよび競合サイトのレポートを作成し、改めてお送りいたします。今しばらくお待ちくださいますようお願いいたします。',
            // POST /api/lead/inquiries(画面からは使われなくなったが、API は残してある)が返すエラーの文言。
            'error_message' => 'お問い合わせを送れませんでした。少し時間をおいて、もう一度お試しください。',
        ],
        'staff' => [
            // :company は会社名に置き換える
            'subject' => '【3〜5社比較のお問い合わせ】:company様',
            'greeting' => 'サイトが読めなかったお客様から、3〜5社比較のお問い合わせが届きました',
            // 依頼ED: B(自社サイトが読めない)になった時点で自動で送る通知(お客様がボタンを押したものではない)
            'subject_auto' => [
                'auto_self_unreachable' => '【自社サイト読み取り不可・自動通知】:company様',
                'auto_competitor_unreachable' => '【競合サイト読み取り不可・自動通知】:company様',
            ],
            'greeting_auto' => [
                'auto_self_unreachable' => '自社サイトが読めなかったお客様がいます(お客様の操作によらない自動通知です)',
                'auto_competitor_unreachable' => '競合サイトが読めなかったお客様がいます(お客様の操作によらない自動通知です)',
            ],
            'source_label' => 'お問い合わせの経路: ',
            'source' => [
                'button' => 'お客様がお問い合わせボタンを押した',
                'auto_self_unreachable' => '自社サイト読み取り不可・自動通知',
                'auto_competitor_unreachable' => '競合サイト読み取り不可・自動通知',
            ],
            // 依頼EE: 担当者がレポートを作れるよう、サイトごとの状態をメール本文に載せる
            'self_state_label' => '御社サイトの状態: ',
            'competitor_state_label' => '競合サイトの状態: ',
            'state' => [
                'ok' => '診断できた',
                'blocked' => '読み取れなかった',
                'not_diagnosed' => '診断していない',
            ],
            'intro' => '管理画面から3〜5社比較を作り、お送りしてください。',
            'unreachable_side' => [
                'self' => '自社サイト',
                'competitor' => '競合サイト',
            ],
            'reason_with_status' => 'このシステムからのアクセスを拒否されました(HTTPの状態コード: :status)',
            'reason_without_status' => 'このシステムからのアクセスを拒否されました(HTTPの状態コードは記録されていません)',
            'no_analysis' => 'なし(自社サイトが読めなかったため、診断は始めていません)',
            'no_competitor_url' => '(入力なし)',
            'admin_link_label' => '管理画面で診断を開く',
        ],
    ],
];
