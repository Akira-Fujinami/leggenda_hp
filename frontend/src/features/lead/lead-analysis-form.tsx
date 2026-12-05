"use client";

import { type ReactNode, useEffect, useRef, useState } from "react";
import { zodResolver } from "@hookform/resolvers/zod";
import { useForm } from "react-hook-form";
import { z } from "zod";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { ApiError } from "@/lib/api-client";
import { ComparisonInquiry } from "@/features/lead/comparison-inquiry";
import { useRequestLeadInquiry, useStartLeadAnalysis } from "@/features/lead/hooks";
import { isLeadTokenError, LeadTokenError } from "@/features/lead/lead-token-error";
import { SiteStatusRows } from "@/features/lead/site-status-rows";
import type { LeadInquiryTexts, SiteStatusRow } from "@/types/lead";

const analysisSchema = z.object({
  self_url: z.string().min(1, "自社サイトのURLを入力してください。").max(2048),
  competitor_url: z.string().max(2048).optional().or(z.literal("")),
});

type AnalysisFormValues = z.infer<typeof analysisSchema>;

// 依頼BB-1: 「指定しない」が既定。react-hook-formのregister()が前提とする
// ネイティブ入力ではなくボタン群での選択のため、RHFの外側で素朴な
// useStateとして持つ(この画面の他の値と違い、任意のどれを選んでも常に
// 妥当なのでzodバリデーションの対象にしない)。
type RecruitmentTrack = "unspecified" | "new_graduate" | "career";

const RECRUITMENT_TRACK_OPTIONS: { value: RecruitmentTrack; label: string }[] = [
  { value: "new_graduate", label: "新卒採用" },
  { value: "career", label: "キャリア採用（中途）" },
  { value: "unspecified", label: "指定しない" },
];

/**
 * header: フォームの上に出す見出し(STEP 2/2 など)。依頼EA の専用画面に切り替えたときは、フォームと一緒に隠す。
 */
export function LeadAnalysisForm({
  token,
  onStarted,
  header,
}: {
  token: string;
  onStarted: (analysisId: number) => void;
  header?: ReactNode;
}) {
  const start = useStartLeadAnalysis(token);
  const [recruitmentTrack, setRecruitmentTrack] = useState<RecruitmentTrack>("unspecified");
  // 依頼EA: 「別のURLで診断する」で閉じた SELF_URL_UNREACHABLE のエラー。次に送って届いた新しいエラーでは、また専用画面を出す。
  const [dismissedError, setDismissedError] = useState<unknown>(null);
  const {
    register,
    handleSubmit,
    formState: { errors },
  } = useForm<AnalysisFormValues>({
    resolver: zodResolver(analysisSchema),
    defaultValues: { self_url: "", competitor_url: "" },
  });

  const onSubmit = (values: AnalysisFormValues) => {
    requestBrowserNotificationPermission();
    start.mutate(
      {
        self_url: values.self_url,
        competitor_url: values.competitor_url || undefined,
        // 「指定しない」はキー自体を送らない ―― 送らなければ挙動が
        // 一切変わらないことの唯一の保証経路(依頼BB-1)。
        recruitment_track: recruitmentTrack === "unspecified" ? undefined : recruitmentTrack,
      },
      { onSuccess: (res) => onStarted(res.data.analysis_id) },
    );
  };

  // トークン照合失敗(未指定/期限切れ/使用済み/該当なし)は理由を出さず、
  // 常に同じ文言+「最初からやり直す」導線に寄せる。それ以外(混雑・利用回数
  // 上限等)は、リード本人の対応可否が異なるため既存の個別メッセージのまま出す。
  if (isLeadTokenError(start.error)) {
    return <LeadTokenError />;
  }

  const selfUnreachableInquiry = selfUnreachableInquiryTexts(start.error);
  // 依頼EA: SELF_URL_UNREACHABLE は、フォームの上の赤い枠ではなく専用の画面で伝える(フォームに戻ったあとも赤い枠は出さない)。
  const generalError = start.error instanceof ApiError && !selfUnreachableInquiry ? start.error.message : null;
  const showSelfUnreachableScreen = selfUnreachableInquiry !== null && start.error !== dismissedError;

  // フォームは隠すだけで外さない ―― 「別のURLで診断する」で戻ったとき、入力したURLと採用区分をそのまま残すため。
  return (
    <>
      {showSelfUnreachableScreen && selfUnreachableInquiry && (
        <SelfUnreachableScreen
          token={token}
          texts={selfUnreachableInquiry}
          siteRows={selfUnreachableSiteRows(start.error)}
          onBack={() => setDismissedError(start.error)}
        />
      )}
      <div className="space-y-6" hidden={showSelfUnreachableScreen} data-testid="lead-analysis-form-area">
        {header}
        <form onSubmit={handleSubmit(onSubmit)} className="space-y-4" noValidate>
          {generalError && (
            <Alert variant="destructive">
              <AlertDescription>{generalError}</AlertDescription>
            </Alert>
          )}

          <div className="space-y-2">
            <Label htmlFor="self_url">貴社の採用サイト URL</Label>
            <Input id="self_url" placeholder="https://recruit.example.co.jp/" {...register("self_url")} />
            {errors.self_url && <p className="text-sm text-destructive">{errors.self_url.message}</p>}
            <p className="text-xs text-muted-foreground">採用サイトのトップページをご入力ください。</p>
          </div>

          <div className="space-y-2">
            <Label htmlFor="competitor_url">
              比較したい企業の採用サイト URL<span className="lead-optional">(任意・1件まで)</span>
            </Label>
            <Input id="competitor_url" placeholder="https://recruit.example.com/" {...register("competitor_url")} />
            <p className="text-xs text-muted-foreground">候補者が併願しそうな企業を選ぶと、差が見えやすくなります。</p>
          </div>

          <RecruitmentTrackSelector value={recruitmentTrack} onChange={setRecruitmentTrack} />

          <LeadUrlGuidance />

          <Button type="submit" className="w-full" disabled={start.isPending}>
            {start.isPending ? "診断を開始しています…" : "診断をはじめる"}
          </Button>
        </form>
      </div>
    </>
  );
}

/**
 * 依頼DY: 自社サイトが読めなかった(SELF_URL_UNREACHABLE)ときは、応答に「お問い合わせ」の文言(inquiry)が入っている。
 * 入っていなければ(古い応答など)ボタンは出さない。
 */
function selfUnreachableInquiryTexts(error: unknown): LeadInquiryTexts | null {
  if (!(error instanceof ApiError) || error.errorCode !== "SELF_URL_UNREACHABLE") return null;
  const inquiry = error.body?.inquiry;
  if (!inquiry || typeof inquiry !== "object" || typeof (inquiry as LeadInquiryTexts).button_label !== "string") return null;
  return inquiry as LeadInquiryTexts;
}

/**
 * 依頼EB: SELF_URL_UNREACHABLE の応答に入っている、サイトごとの結果の行(御社 ✕、競合URLの入力があれば競合 －)。
 */
function selfUnreachableSiteRows(error: unknown): SiteStatusRow[] {
  if (!(error instanceof ApiError)) return [];
  const rows = error.body?.site_rows;
  return Array.isArray(rows) ? (rows as SiteStatusRow[]) : [];
}

/**
 * 依頼DY・EA・EB: B(自社サイトが読めない)ときの専用の画面。1つの枠に、上から、サイトごとの結果・案内と
 * 「お問い合わせ(3〜5社の比較をお送りします)」・「別のURLで診断する」(onBack、URL入力フォームへ戻す)。
 * 文言はすべてバックエンドの config から届いたもの。
 * お問い合わせは診断が始まっていないので、診断番号の無い POST /api/lead/inquiries へ送る(回数は使わない)。
 * 同じページの中で表示を切り替えるだけ(ページの履歴は増やさない)なので、ブラウザの「戻る」は今までどおり前のページへ戻る。
 */
function SelfUnreachableScreen({
  token,
  texts,
  siteRows,
  onBack,
}: {
  token: string;
  texts: LeadInquiryTexts;
  siteRows: SiteStatusRow[];
  onBack: () => void;
}) {
  const mutation = useRequestLeadInquiry(token);
  const boxRef = useRef<HTMLDivElement>(null);

  // 切り替わったことが読み上げソフトにも分かるよう、枠へフォーカスを移す。
  useEffect(() => {
    boxRef.current?.focus();
  }, []);

  return (
    <div
      ref={boxRef}
      tabIndex={-1}
      className="space-y-4 rounded-md border p-4 text-center outline-none"
      data-testid="self-unreachable-screen"
    >
      {siteRows.length > 0 && <SiteStatusRows rows={siteRows} />}
      <ComparisonInquiry
        texts={texts}
        onSubmit={(onDone) => mutation.mutate(undefined, { onSuccess: onDone })}
        isPending={mutation.isPending}
        isError={mutation.isError}
        result={mutation.isSuccess ? mutation.data.data : null}
      />
      {texts.retry_button_label && (
        <Button type="button" variant="outline" onClick={onBack}>
          {texts.retry_button_label}
        </Button>
      )}
    </div>
  );
}

/**
 * 依頼AS-3(2026-09-03): 診断完了時のブラウザ通知(タブを開いている間のみ、
 * Web Pushは対象外)のための許可要求。Notification.requestPermission()は
 * ユーザー操作(この場合は「診断をはじめる」ボタンの押下)を起点に呼ぶ必要が
 * あるブラウザが多いため、ここで呼ぶ。既に許可/拒否が確定している場合は
 * 何もしない(拒否後に毎回聞き直さない)。未対応ブラウザでも例外を投げず、
 * 画面には一切影響させない。
 */
function requestBrowserNotificationPermission(): void {
  if (typeof window === "undefined" || !("Notification" in window)) return;
  if (Notification.permission !== "default") return;
  void Notification.requestPermission();
}

/**
 * 依頼BB-1(2026-09-08): 新卒採用／キャリア採用（中途）の区別。採用サイトに
 * 両方のページが同居していることが多く、区別せずに巡回すると混合像に
 * なってしまうための選択(既定は「指定しない」=現在の挙動のまま)。
 * この画面にはSelect/RadioGroupのUIコンポーネントが無いため、既存の
 * Buttonのvariant("default"=選択中/"outline"=未選択)だけで組む
 * (新しいCSS・globals.cssの:rootトークンを追加しない)。
 */
function RecruitmentTrackSelector({
  value,
  onChange,
}: {
  value: "unspecified" | "new_graduate" | "career";
  onChange: (value: "unspecified" | "new_graduate" | "career") => void;
}) {
  return (
    <div className="space-y-2">
      <Label>採用区分</Label>
      <div className="flex flex-wrap gap-2" role="radiogroup" aria-label="採用区分">
        {RECRUITMENT_TRACK_OPTIONS.map((option) => (
          <Button
            key={option.value}
            type="button"
            variant={value === option.value ? "default" : "outline"}
            size="sm"
            aria-pressed={value === option.value}
            onClick={() => onChange(option.value)}
          >
            {option.label}
          </Button>
        ))}
      </div>
      <p className="text-xs text-muted-foreground">
        新卒・キャリア（中途）のどちらか一方に絞って分析したい場合にお選びください。自社・競合の両方に同じ区分が適用されます。
      </p>
    </div>
  );
}

/**
 * 2026-08-18追加: どのURLを入力すればよいかのガイダンス枠(入力欄の下・
 * ボタンの上)。文言は依頼者指定の原文どおり(要約・変更しないこと)。
 * ○はネイビー・×はコーラルの丸で区別する(依頼者指定、ロゴの2色以外の
 * 色は増やさない)。
 */
function LeadUrlGuidance() {
  const items: { mark: "o" | "x"; title: string; body: string }[] = [
    {
      mark: "o",
      title: "採用サイトのトップページ",
      body: "採用専用サイトをお持ちであれば、そのトップページが最適です。例：recruit.example.co.jp　/　example.co.jp/recruit/",
    },
    {
      mark: "o",
      title: "コーポレートサイトの「採用情報」ページ",
      body: "専用サイトが無い場合は、こちらでも診断できます。新卒・中途のいずれかに特化したページでも構いません。",
    },
    {
      mark: "x",
      title: "求人媒体の掲載ページ",
      body: "リクナビ・マイナビ・doda・Indeed などの掲載ページは、媒体の書式を診断することになり、貴社ご自身の発信を評価できません。",
    },
    {
      mark: "x",
      title: "求人一覧だけのページ・ログインが必要なページ",
      body: "募集要項の一覧のみのページや、会員登録・ログインを求められるページは、読み取れる情報がごく限られます。",
    },
  ];

  return (
    <div className="space-y-3 border-t pt-4">
      <p className="lead-card-heading text-sm">どのURLを入力すればよいか</p>
      <ul className="space-y-2.5">
        {items.map((item) => (
          <li key={item.title} className="flex gap-2.5">
            <span
              aria-hidden="true"
              className="mt-0.5 flex size-4 shrink-0 items-center justify-center rounded-full text-[10px] font-bold text-white"
              style={{ backgroundColor: item.mark === "o" ? "var(--lead-navy)" : "var(--lead-coral)" }}
            >
              {item.mark === "o" ? "○" : "×"}
            </span>
            <span>
              <span className="block text-sm font-bold">{item.title}</span>
              <span className="text-xs text-muted-foreground">{item.body}</span>
            </span>
          </li>
        ))}
      </ul>
    </div>
  );
}
