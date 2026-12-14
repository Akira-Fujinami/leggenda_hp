import { describe, expect, it } from "vitest";
import { render, screen } from "@testing-library/react";
import { SentenceLines, splitSentences } from "@/features/lead/sentence-lines";

describe("SentenceLines", () => {
  it("「。」の後ろで区切り、1文ごとに別の行で出す", () => {
    render(<SentenceLines text="一つ目です。二つ目です。三つ目です。" />);

    const lines = screen.getAllByTestId("sentence-line");
    expect(lines.map((l) => l.textContent)).toEqual(["一つ目です。", "二つ目です。", "三つ目です。"]);
  });

  it("「。」が無い文言は、そのまま1行で出す", () => {
    render(<SentenceLines text="句点の無い文言" />);

    expect(screen.getAllByTestId("sentence-line").map((l) => l.textContent)).toEqual(["句点の無い文言"]);
  });

  it("末尾に「。」が無い文も落とさない / 空の文言は何も出さない", () => {
    expect(splitSentences("前の文。あとの文")).toEqual(["前の文。", "あとの文"]);
    expect(splitSentences("")).toEqual([]);
  });

  it("各行に、文節で折り返し・行の長さをそろえる指定を付ける", () => {
    render(<SentenceLines text="一つ目です。" />);

    const style = screen.getByTestId("sentence-line").getAttribute("style") ?? "";
    expect(style).toContain("word-break: auto-phrase");
    expect(style).toContain("text-wrap: balance");
  });
});
