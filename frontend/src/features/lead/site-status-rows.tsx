import type { SiteStatusRow } from "@/types/lead";

const SYMBOLS: Record<SiteStatusRow["status"], { mark: string; color: string }> = {
  ok: { mark: "✓", color: "var(--lead-navy)" },
  blocked: { mark: "✕", color: "var(--lead-coral)" },
  not_diagnosed: { mark: "－", color: "var(--muted-foreground)" },
};

/**
 * 依頼EB: サイトが読めなかったとき(B・C)に、枠の一番上に出す「サイトごとの結果」(御社サイト ✓ 診断できました、など)。
 * B と C で同じ部品を使い、行の高さ・記号・文字の大きさをそろえる。文言はすべてバックエンドの config('lead.site_status')。
 *
 * 記号だけ・色だけで意味を伝えない: 記号の横に必ず文字(text)を並べる。記号は role="img" で、読み上げでは text として読まれる
 * (同じ言葉を二度読ませないよう、横の文字は読み上げから外す)。記号の色はこの画面で使っているロゴの2色(紺=✓、コーラル=✕)。
 */
export function SiteStatusRows({ rows }: { rows: SiteStatusRow[] }) {
  return (
    <ul className="space-y-2 text-left" data-testid="site-status-rows">
      {rows.map((row) => {
        const symbol = SYMBOLS[row.status];
        return (
          <li key={row.site} className="flex min-h-7 items-center gap-3 text-sm" data-site={row.site} data-status={row.status}>
            <span className="w-24 shrink-0 font-bold">{row.label}</span>
            <span
              role="img"
              aria-label={row.text}
              className="w-4 shrink-0 text-center text-base font-bold leading-none"
              style={{ color: symbol.color }}
            >
              {symbol.mark}
            </span>
            <span aria-hidden="true">{row.text}</span>
          </li>
        );
      })}
    </ul>
  );
}
