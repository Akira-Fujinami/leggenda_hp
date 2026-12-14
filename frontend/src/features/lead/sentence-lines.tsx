import type { CSSProperties } from "react";

/**
 * 依頼EF: 案内文を「。」の後ろで区切り、1文ごとに別の行で出す。文言(バックエンドの config)はそのまま、表示のときに分けるだけ。
 * 「。」が無い文言は、1行でそのまま出す。
 * 各行は、文節の途中で折り返さず(word-break: auto-phrase)、行の長さをそろえる(text-wrap: balance)。
 * 対応していないブラウザではこの2つが無視されるだけで、表示は崩れない。
 */
const LINE_STYLE = { wordBreak: "auto-phrase", textWrap: "balance" } as CSSProperties;

export function splitSentences(text: string): string[] {
  return text
    .split(/(?<=。)/)
    .map((sentence) => sentence.trim())
    .filter((sentence) => sentence !== "");
}

export function SentenceLines({ text, className }: { text: string; className?: string }) {
  return (
    <>
      {splitSentences(text).map((sentence, index) => (
        <p key={index} className={className} style={LINE_STYLE} data-testid="sentence-line">
          {sentence}
        </p>
      ))}
    </>
  );
}
