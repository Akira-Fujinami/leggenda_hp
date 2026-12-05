import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { LeadResults } from "@/features/lead/lead-results";
import { useRequestConsultation } from "@/features/lead/hooks";
import type { LeadResults as LeadResultsType } from "@/types/lead";

vi.mock("@/features/lead/hooks", () => ({
  useRequestConsultation: vi.fn(),
}));

const mockUseRequestConsultation = vi.mocked(useRequestConsultation);

function mockConsultationState(overrides: Partial<ReturnType<typeof useRequestConsultation>> = {}) {
  mockUseRequestConsultation.mockReturnValue({
    mutate: vi.fn(),
    isPending: false,
    isSuccess: false,
    isError: false,
    data: undefined,
    ...overrides,
  } as ReturnType<typeof useRequestConsultation>);
}

// 2026-08-03の構成変更後、この画面は診断内容そのものを一切描かない。
// websitesは受け取るが表示には使わないため、フィクスチャも空で足りる
// (中身のある値を置くと「画面に出ているはず」という誤解を生む)。
function baseResults(overrides: Partial<LeadResultsType> = {}): LeadResultsType {
  return {
    status: "completed",
    reports: { docx: "ready", pdf: "ready" },
    websites: [],
    ...overrides,
  };
}

describe("LeadResults", () => {
  beforeEach(() => {
    mockConsultationState();
  });

  it("PDFのダウンロードリンクと相談導線だけを出し、診断内容そのものは画面に描かない", () => {
    render(<LeadResults results={baseResults()} token="tok" analysisId={1} onRetry={vi.fn()} />);

    expect(screen.getByText("診断結果をPDFにまとめました")).toBeInTheDocument();
    expect(screen.getByRole("link", { name: "PDFでダウンロード" })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "相談をリクエストする" })).toBeInTheDocument();

    // 画面に残していた診断内容(6軸・4観点・データ品質・改善提案)は出さない。
    expect(screen.queryByText("自社ページの分析結果")).not.toBeInTheDocument();
    expect(screen.queryByText(/4つの観点/)).not.toBeInTheDocument();
    expect(screen.queryByText(/採用サイトとして重要な4観点/)).not.toBeInTheDocument();
    expect(screen.queryByText("特に改善効果が見込まれる項目")).not.toBeInTheDocument();
  });

  it("Wordのダウンロードは画面に出さない(PDFのみ、2026-08-03のユーザー判断)", () => {
    render(<LeadResults results={baseResults()} token="tok" analysisId={1} onRetry={vi.fn()} />);

    expect(screen.queryByText("Wordでダウンロード")).not.toBeInTheDocument();
  });

  it("PDFのリンク先はレポート取得エンドポイントを指す", () => {
    render(<LeadResults results={baseResults()} token="tok" analysisId={7} onRetry={vi.fn()} />);

    expect(screen.getByRole("link", { name: "PDFでダウンロード" })).toHaveAttribute(
      "href",
      expect.stringContaining("/lead/analyses/7/report"),
    );
  });

  it("PDF生成中はリンクではなく準備中の状態を出す(壊れたリンクを踏ませない)", () => {
    const processing = baseResults({ reports: { docx: "ready", pdf: "processing" } });

    render(<LeadResults results={processing} token="tok" analysisId={1} onRetry={vi.fn()} />);

    expect(screen.queryByRole("link", { name: /PDF/ })).not.toBeInTheDocument();
    expect(screen.getByRole("button", { name: "PDFでダウンロード(準備中…)" })).toBeDisabled();
  });

  it("PDFが出せなかった場合、黙って空白にせず理由と次の導線を出す", () => {
    const unavailable = baseResults({ reports: { docx: "ready", pdf: "unavailable" } });

    render(<LeadResults results={unavailable} token="tok" analysisId={1} onRetry={vi.fn()} />);

    expect(screen.queryByRole("link", { name: /PDF/ })).not.toBeInTheDocument();
    expect(screen.getByText(/PDFのご用意ができませんでした/)).toBeInTheDocument();
    // 画面に何も残らない状態を作らない ―― 相談導線は必ず残る。
    expect(screen.getByRole("button", { name: "相談をリクエストする" })).toBeInTheDocument();
  });

  it("自社サイトの分析が白紙(skipped)の場合、再挑戦導線を出し相談導線は出さない", async () => {
    const user = userEvent.setup();
    const onRetry = vi.fn();
    const skipped = baseResults({ reports: { docx: "skipped", pdf: "skipped" } });

    render(<LeadResults results={skipped} token="tok" analysisId={1} onRetry={onRetry} />);

    expect(screen.getByText("今回はご用意できる診断結果がありませんでした。")).toBeInTheDocument();
    expect(screen.getByText(/ご利用回数に含まれておりません/)).toBeInTheDocument();
    // 診断回数を消費していないため、比較したい他社を前提とした相談導線は出さない。
    expect(screen.queryByRole("button", { name: "相談をリクエストする" })).not.toBeInTheDocument();
    expect(screen.queryByRole("link", { name: /PDF/ })).not.toBeInTheDocument();

    await user.click(screen.getByRole("button", { name: "別のURLで試す" }));
    expect(onRetry).toHaveBeenCalledTimes(1);
  });

  it("競合サイトがアクセスを拒否していた場合、理由と、別の競合でもう一度診断するボタンを出す(PDFはそのまま)", async () => {
    const onRetry = vi.fn();
    render(
      <LeadResults
        results={baseResults({ competitor_notice: { code: "competitor_access_blocked", message: "競合サイトがアクセスを制限しています。", can_retry: true } })}
        token="tok"
        analysisId={1}
        onRetry={onRetry}
      />,
    );

    expect(screen.getByText("競合サイトがアクセスを制限しています。")).toBeInTheDocument();
    expect(screen.getByRole("link", { name: "PDFでダウンロード" })).toBeInTheDocument();
    await userEvent.click(screen.getByRole("button", { name: "別の競合サイトで、もう一度診断する" }));
    expect(onRetry).toHaveBeenCalledTimes(1);
  });

  it("回数が残っていなければ、案内だけを出しボタンは出さない", () => {
    render(
      <LeadResults
        results={baseResults({ competitor_notice: { code: "competitor_access_blocked", message: "競合サイトがアクセスを制限しています。", can_retry: false } })}
        token="tok"
        analysisId={1}
        onRetry={vi.fn()}
      />,
    );

    expect(screen.getByText("競合サイトがアクセスを制限しています。")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "別の競合サイトで、もう一度診断する" })).not.toBeInTheDocument();
  });

  it("比べる材料の量がそろっていないときは、注記を出す(PDFはそのまま)", () => {
    render(
      <LeadResults
        results={baseResults({ comparison_notice: { code: "self_blocked", message: "ご注意：比較の結果は参考としてご覧ください。" } })}
        token="tok"
        analysisId={1}
        onRetry={vi.fn()}
      />,
    );

    expect(screen.getByTestId("comparison-notice")).toHaveTextContent("ご注意：比較の結果は参考としてご覧ください。");
    expect(screen.getByRole("link", { name: "PDFでダウンロード" })).toBeInTheDocument();
  });

  it("一部のデータが取得できなかった場合は、その旨をPDFを渡す前に伝える", () => {
    render(<LeadResults results={baseResults({ status: "partial" })} token="tok" analysisId={1} onRetry={vi.fn()} />);

    expect(screen.getByText(/一部のデータは取得できませんでした/)).toBeInTheDocument();
  });

  it("shows a confirmation dialog before sending the consultation request", async () => {
    const user = userEvent.setup();
    const mutate = vi.fn();
    mockConsultationState({ mutate });

    render(<LeadResults results={baseResults()} token="tok" analysisId={1} onRetry={vi.fn()} />);

    expect(mutate).not.toHaveBeenCalled();
    await user.click(screen.getByRole("button", { name: "相談をリクエストする" }));

    expect(screen.getByText("相談をリクエストしますか？")).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "リクエストする" }));

    expect(mutate).toHaveBeenCalledTimes(1);
  });

  it("shows a success message once the consultation request is newly accepted", () => {
    mockConsultationState({ isSuccess: true, data: { data: { already_requested: false } } as never });

    render(<LeadResults results={baseResults()} token="tok" analysisId={1} onRetry={vi.fn()} />);

    expect(screen.getByText("ご相談リクエストを受け付けました")).toBeInTheDocument();
  });

  it("honestly reports a repeat click as already requested, not as a fresh success", () => {
    mockConsultationState({ isSuccess: true, data: { data: { already_requested: true } } as never });

    render(<LeadResults results={baseResults()} token="tok" analysisId={1} onRetry={vi.fn()} />);

    expect(screen.getByText("既にご相談リクエストを受け付けています")).toBeInTheDocument();
  });

  it("shows an error message when the consultation request fails, without pretending it succeeded", () => {
    mockConsultationState({ isError: true });

    render(<LeadResults results={baseResults()} token="tok" analysisId={1} onRetry={vi.fn()} />);

    expect(screen.getByText("送信に失敗しました。しばらくしてから再度お試しください。")).toBeInTheDocument();
  });
  describe("依頼DY: 競合サイトが読めなかったときの「お問い合わせ(3〜5社の比較をお送りします)」", () => {
    const inquiry = {
      message: "競合の比較をご希望でしたら、お問い合わせください。",
      button_label: "お問い合わせ（3〜5社の比較をお送りします）",
      confirm_title: "お問い合わせを送りますか？",
      confirm_body: "担当者へお送りします。",
      confirm_button: "送る",
      cancel_button: "やめる",
      done_message: "お問い合わせを受け付けました。担当者よりご連絡します。",
      already_done_message: "お問い合わせは受け付け済みです。担当者よりご連絡します。",
      error_message: "お問い合わせを送れませんでした。",
    };
    const siteRows = [
      { site: "self" as const, label: "御社サイト", status: "ok" as const, text: "診断できました" },
      { site: "competitor" as const, label: "競合サイト", status: "blocked" as const, text: "アクセスが制限されていて、読み取れませんでした" },
    ];
    const blocked = (canRetry = true, pdf: "ready" | "unavailable" = "ready") =>
      baseResults({
        reports: { docx: pdf, pdf },
        competitor_notice: {
          code: "competitor_access_blocked",
          message: "競合サイトがアクセスを制限しています。",
          can_retry: canRetry,
          inquiry,
          site_rows: siteRows,
        },
      });

    it("依頼EB: 枠を1つにまとめ、上から結果の2行(御社 ✓・競合 ✕)・短い案内・PDF・お問い合わせ・別の競合での再診断を出す", () => {
      render(<LeadResults results={blocked()} token="tok" analysisId={1} onRetry={vi.fn()} />);

      const box = screen.getByTestId("competitor-notice");
      const rows = within(box).getAllByRole("listitem");
      expect(rows).toHaveLength(2);
      expect(rows[0]).toHaveTextContent("御社サイト");
      expect(within(rows[0]).getByRole("img", { name: "診断できました" })).toHaveTextContent("✓");
      expect(within(rows[0]).getByText("診断できました")).toBeInTheDocument();
      expect(rows[1]).toHaveTextContent("競合サイト");
      expect(within(rows[1]).getByRole("img", { name: "アクセスが制限されていて、読み取れませんでした" })).toHaveTextContent("✕");
      expect(within(rows[1]).getByText("アクセスが制限されていて、読み取れませんでした")).toBeInTheDocument();

      expect(within(box).getByText("競合サイトがアクセスを制限しています。")).toBeInTheDocument();
      expect(within(box).getByRole("link", { name: "PDFでダウンロード" })).toBeInTheDocument();
      expect(within(box).getByText(inquiry.message)).toBeInTheDocument();
      expect(within(box).getByRole("button", { name: inquiry.button_label })).toBeInTheDocument();
      expect(within(box).getByRole("button", { name: "別の競合サイトで、もう一度診断する" })).toBeInTheDocument();

      // 「診断結果をPDFにまとめました」の別の枠と、相談の枠は出さない
      expect(screen.queryByText("診断結果をPDFにまとめました")).not.toBeInTheDocument();
      expect(screen.getAllByRole("link", { name: "PDFでダウンロード" })).toHaveLength(1);
      expect(screen.queryByRole("button", { name: "相談をリクエストする" })).not.toBeInTheDocument();

      // 並び順: 結果の行 → 案内 → PDF → お問い合わせ → 別の競合
      const order = [
        within(box).getByTestId("site-status-rows"),
        within(box).getByText("競合サイトがアクセスを制限しています。"),
        within(box).getByRole("link", { name: "PDFでダウンロード" }),
        within(box).getByRole("button", { name: inquiry.button_label }),
        within(box).getByRole("button", { name: "別の競合サイトで、もう一度診断する" }),
      ];
      for (let i = 1; i < order.length; i++) {
        expect(order[i - 1].compareDocumentPosition(order[i]) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
      }
    });

    it("依頼EB: PDFが用意できなかったときは、枠の中でその旨を出す", () => {
      render(<LeadResults results={blocked(true, "unavailable")} token="tok" analysisId={1} onRetry={vi.fn()} />);

      const box = screen.getByTestId("competitor-notice");
      expect(within(box).getByText(/PDFのご用意ができませんでした/)).toBeInTheDocument();
      expect(screen.queryByRole("link", { name: "PDFでダウンロード" })).not.toBeInTheDocument();
    });

    it("案内・お問い合わせ・別の競合での再診断の3つを出し、相談ボタンは重ねて出さない", () => {
      render(<LeadResults results={blocked()} token="tok" analysisId={1} onRetry={vi.fn()} />);

      expect(screen.getByText("競合サイトがアクセスを制限しています。")).toBeInTheDocument();
      expect(screen.getByText(inquiry.message)).toBeInTheDocument();
      expect(screen.getByRole("button", { name: inquiry.button_label })).toBeInTheDocument();
      expect(screen.getByRole("button", { name: "別の競合サイトで、もう一度診断する" })).toBeInTheDocument();
      expect(screen.queryByRole("button", { name: "相談をリクエストする" })).not.toBeInTheDocument();
    });

    it("回数が残っていなくても、お問い合わせのボタンは出す", () => {
      render(<LeadResults results={blocked(false)} token="tok" analysisId={1} onRetry={vi.fn()} />);

      expect(screen.getByRole("button", { name: inquiry.button_label })).toBeInTheDocument();
      expect(screen.queryByRole("button", { name: "別の競合サイトで、もう一度診断する" })).not.toBeInTheDocument();
    });

    it("確かめてから、相談リクエストのAPIへ1回送る", async () => {
      const user = userEvent.setup();
      const mutate = vi.fn();
      mockConsultationState({ mutate });

      render(<LeadResults results={blocked()} token="tok" analysisId={7} onRetry={vi.fn()} />);
      await user.click(screen.getByRole("button", { name: inquiry.button_label }));
      expect(screen.getByText(inquiry.confirm_title)).toBeInTheDocument();
      expect(mutate).not.toHaveBeenCalled();
      await user.click(screen.getByRole("button", { name: "送る" }));

      expect(mutate).toHaveBeenCalledTimes(1);
      expect(mockUseRequestConsultation).toHaveBeenCalledWith("tok", 7);
    });

    it("送れたら「担当者よりご連絡します」、送り済みならその旨を出す", () => {
      mockConsultationState({ isSuccess: true, data: { data: { already_requested: false } } as never });
      const { unmount } = render(<LeadResults results={blocked()} token="tok" analysisId={1} onRetry={vi.fn()} />);
      expect(screen.getByText(inquiry.done_message)).toBeInTheDocument();
      unmount();

      mockConsultationState({ isSuccess: true, data: { data: { already_requested: true } } as never });
      render(<LeadResults results={blocked()} token="tok" analysisId={1} onRetry={vi.fn()} />);
      expect(screen.getByText(inquiry.already_done_message)).toBeInTheDocument();
    });

    it("送れなかったときは、送れなかったと出す", () => {
      mockConsultationState({ isError: true });
      render(<LeadResults results={blocked()} token="tok" analysisId={1} onRetry={vi.fn()} />);

      expect(screen.getByText(inquiry.error_message)).toBeInTheDocument();
    });
  });
});
