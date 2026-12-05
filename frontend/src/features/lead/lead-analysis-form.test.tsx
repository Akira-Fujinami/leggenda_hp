import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { LeadAnalysisForm } from "@/features/lead/lead-analysis-form";
import { useRequestLeadInquiry, useStartLeadAnalysis } from "@/features/lead/hooks";
import { ApiError } from "@/lib/api-client";

const mutateMock = vi.fn();

vi.mock("@/features/lead/hooks", () => ({
  useStartLeadAnalysis: vi.fn(),
  useRequestLeadInquiry: vi.fn(),
}));

const mockUseStartLeadAnalysis = vi.mocked(useStartLeadAnalysis);
const mockUseRequestLeadInquiry = vi.mocked(useRequestLeadInquiry);

describe("LeadAnalysisForm", () => {
  beforeEach(() => {
    mockUseStartLeadAnalysis.mockReturnValue({
      mutate: mutateMock,
      isPending: false,
      error: null,
    } as ReturnType<typeof useStartLeadAnalysis>);
  });

  it("requires the self site URL", async () => {
    const user = userEvent.setup();
    render(<LeadAnalysisForm token="abc" onStarted={vi.fn()} />);

    await user.click(screen.getByRole("button", { name: "診断をはじめる" }));

    expect(await screen.findByText("自社サイトのURLを入力してください。")).toBeInTheDocument();
    expect(mutateMock).not.toHaveBeenCalled();
  });

  it("submits self_url alone when the competitor URL is left blank", async () => {
    const user = userEvent.setup();
    render(<LeadAnalysisForm token="abc" onStarted={vi.fn()} />);

    await user.type(screen.getByLabelText("貴社の採用サイト URL"), "https://example.com");
    await user.click(screen.getByRole("button", { name: "診断をはじめる" }));

    await waitFor(() => {
      expect(mutateMock).toHaveBeenCalledWith(
        { self_url: "https://example.com", competitor_url: undefined },
        expect.anything(),
      );
    });
  });

  it("submits both self and competitor URLs when both are provided", async () => {
    const user = userEvent.setup();
    render(<LeadAnalysisForm token="abc" onStarted={vi.fn()} />);

    await user.type(screen.getByLabelText("貴社の採用サイト URL"), "https://example.com");
    await user.type(screen.getByLabelText("比較したい企業の採用サイト URL(任意・1件まで)"), "https://competitor.example.com");
    await user.click(screen.getByRole("button", { name: "診断をはじめる" }));

    await waitFor(() => {
      expect(mutateMock).toHaveBeenCalledWith(
        { self_url: "https://example.com", competitor_url: "https://competitor.example.com" },
        expect.anything(),
      );
    });
  });

  it("calls onStarted with the returned analysis id on success", async () => {
    const user = userEvent.setup();
    const onStarted = vi.fn();
    mutateMock.mockImplementation((_input, options) => {
      options.onSuccess({ data: { analysis_id: 42 } });
    });

    render(<LeadAnalysisForm token="abc" onStarted={onStarted} />);
    await user.type(screen.getByLabelText("貴社の採用サイト URL"), "https://example.com");
    await user.click(screen.getByRole("button", { name: "診断をはじめる" }));

    await waitFor(() => {
      expect(onStarted).toHaveBeenCalledWith(42);
    });
  });

  it("shows the unified recovery screen instead of the form when the token is missing or invalid, without exposing the reason", async () => {
    mockUseStartLeadAnalysis.mockReturnValue({
      mutate: mutateMock,
      isPending: false,
      error: new ApiError(401, "この診断URLは利用できません。お手数ですが、もう一度お申し込みください。", {}, "LEAD_TOKEN_INVALID", null, "/api/lead/analyses"),
    } as unknown as ReturnType<typeof useStartLeadAnalysis>);

    render(<LeadAnalysisForm token="abc" onStarted={vi.fn()} />);

    expect(screen.getByText("この診断URLは利用できません。お手数ですが、もう一度お申し込みください。")).toBeInTheDocument();
    expect(screen.getByRole("link", { name: "最初からやり直す" })).toHaveAttribute("href", "/lead/start");
    // トークンが壊れている以上、フォームへ再入力させても無駄なので出さない。
    expect(screen.queryByLabelText("貴社の採用サイト URL")).not.toBeInTheDocument();
  });

  it("shows the url guidance block with all four items", () => {
    render(<LeadAnalysisForm token="abc" onStarted={vi.fn()} />);

    expect(screen.getByText("どのURLを入力すればよいか")).toBeInTheDocument();
    expect(screen.getByText("採用サイトのトップページ")).toBeInTheDocument();
    expect(screen.getByText("コーポレートサイトの「採用情報」ページ")).toBeInTheDocument();
    expect(screen.getByText("求人媒体の掲載ページ")).toBeInTheDocument();
    expect(screen.getByText("求人一覧だけのページ・ログインが必要なページ")).toBeInTheDocument();
  });

  /**
   * 依頼AS-3(2026-09-03): 診断完了時のブラウザ通知の許可要求は、
   * ユーザー操作(この「診断をはじめる」ボタンの押下)を起点に行う。
   */
  describe("browser notification permission request (依頼AS-3)", () => {
    let requestPermissionMock: ReturnType<typeof vi.fn>;

    function stubNotification(permission: NotificationPermission) {
      requestPermissionMock = vi.fn();
      vi.stubGlobal("Notification", { permission, requestPermission: requestPermissionMock });
    }

    afterEach(() => {
      vi.unstubAllGlobals();
    });

    it("permission未確定のときはボタン押下で許可を求める", async () => {
      stubNotification("default");
      const user = userEvent.setup();
      render(<LeadAnalysisForm token="abc" onStarted={vi.fn()} />);

      await user.type(screen.getByLabelText("貴社の採用サイト URL"), "https://example.com");
      await user.click(screen.getByRole("button", { name: "診断をはじめる" }));

      expect(requestPermissionMock).toHaveBeenCalledTimes(1);
    });

    it("既に許可/拒否が確定している場合は聞き直さない", async () => {
      stubNotification("denied");
      const user = userEvent.setup();
      render(<LeadAnalysisForm token="abc" onStarted={vi.fn()} />);

      await user.type(screen.getByLabelText("貴社の採用サイト URL"), "https://example.com");
      await user.click(screen.getByRole("button", { name: "診断をはじめる" }));

      expect(requestPermissionMock).not.toHaveBeenCalled();
    });

    it("Notification未対応ブラウザ(jsdomの既定、windowにNotification自体が無い)でも送信自体は行われる", async () => {
      const user = userEvent.setup();
      render(<LeadAnalysisForm token="abc" onStarted={vi.fn()} />);

      await user.type(screen.getByLabelText("貴社の採用サイト URL"), "https://example.com");
      await user.click(screen.getByRole("button", { name: "診断をはじめる" }));

      await waitFor(() => {
        expect(mutateMock).toHaveBeenCalled();
      });
    });
  });

  /**
   * 依頼BB-1: 新卒／キャリア採用の区別。既定は「指定しない」で、選ばなければ
   * 送信ペイロードにrecruitment_trackが含まれない(=現在の挙動を変えない)。
   */
  describe("recruitment track selector (依頼BB-1)", () => {
    it("shows all three options with 指定しない selected by default", () => {
      render(<LeadAnalysisForm token="abc" onStarted={vi.fn()} />);

      const group = screen.getByRole("radiogroup", { name: "採用区分" });
      expect(group).toBeInTheDocument();
      expect(screen.getByRole("button", { name: "新卒採用" })).toBeInTheDocument();
      expect(screen.getByRole("button", { name: "キャリア採用（中途）" })).toBeInTheDocument();
      expect(screen.getByRole("button", { name: "指定しない" })).toHaveAttribute("aria-pressed", "true");
    });

    it("does not send recruitment_track when 指定しない is left selected", async () => {
      const user = userEvent.setup();
      render(<LeadAnalysisForm token="abc" onStarted={vi.fn()} />);

      await user.type(screen.getByLabelText("貴社の採用サイト URL"), "https://example.com");
      await user.click(screen.getByRole("button", { name: "診断をはじめる" }));

      await waitFor(() => {
        expect(mutateMock).toHaveBeenCalledWith(
          { self_url: "https://example.com", competitor_url: undefined, recruitment_track: undefined },
          expect.anything(),
        );
      });
    });

    it("sends recruitment_track: new_graduate when 新卒採用 is selected", async () => {
      const user = userEvent.setup();
      render(<LeadAnalysisForm token="abc" onStarted={vi.fn()} />);

      await user.type(screen.getByLabelText("貴社の採用サイト URL"), "https://example.com");
      await user.click(screen.getByRole("button", { name: "新卒採用" }));
      await user.click(screen.getByRole("button", { name: "診断をはじめる" }));

      await waitFor(() => {
        expect(mutateMock).toHaveBeenCalledWith(
          { self_url: "https://example.com", competitor_url: undefined, recruitment_track: "new_graduate" },
          expect.anything(),
        );
      });
    });

    it("sends recruitment_track: career when キャリア採用（中途） is selected", async () => {
      const user = userEvent.setup();
      render(<LeadAnalysisForm token="abc" onStarted={vi.fn()} />);

      await user.type(screen.getByLabelText("貴社の採用サイト URL"), "https://example.com");
      await user.click(screen.getByRole("button", { name: "キャリア採用（中途）" }));
      await user.click(screen.getByRole("button", { name: "診断をはじめる" }));

      await waitFor(() => {
        expect(mutateMock).toHaveBeenCalledWith(
          { self_url: "https://example.com", competitor_url: undefined, recruitment_track: "career" },
          expect.anything(),
        );
      });
    });

    it("switching selection updates aria-pressed and only the latest choice is submitted", async () => {
      const user = userEvent.setup();
      render(<LeadAnalysisForm token="abc" onStarted={vi.fn()} />);

      await user.click(screen.getByRole("button", { name: "新卒採用" }));
      await user.click(screen.getByRole("button", { name: "キャリア採用（中途）" }));

      expect(screen.getByRole("button", { name: "新卒採用" })).toHaveAttribute("aria-pressed", "false");
      expect(screen.getByRole("button", { name: "キャリア採用（中途）" })).toHaveAttribute("aria-pressed", "true");

      await user.type(screen.getByLabelText("貴社の採用サイト URL"), "https://example.com");
      await user.click(screen.getByRole("button", { name: "診断をはじめる" }));

      await waitFor(() => {
        expect(mutateMock).toHaveBeenCalledWith(
          expect.objectContaining({ recruitment_track: "career" }),
          expect.anything(),
        );
      });
    });
  });

  it("keeps showing the form with the specific message for non-token errors like congestion", () => {
    mockUseStartLeadAnalysis.mockReturnValue({
      mutate: mutateMock,
      isPending: false,
      error: new ApiError(503, "現在混み合っています。しばらくしてから再度お試しください。", {}, "LEAD_ANALYZER_BUSY", null, "/api/lead/analyses"),
    } as unknown as ReturnType<typeof useStartLeadAnalysis>);

    render(<LeadAnalysisForm token="abc" onStarted={vi.fn()} />);

    expect(screen.getByLabelText("貴社の採用サイト URL")).toBeInTheDocument();
    expect(screen.queryByRole("link", { name: "最初からやり直す" })).not.toBeInTheDocument();
  });
  describe("依頼DY・EA・EB: 自社サイトが読めなかったときは、専用の画面に切り替える", () => {
    const inquiry = {
      message: "御社のサイトは、セキュリティ等の設定により、このシステムからは読み取れませんでした。なお、この診断はご利用回数に含まれておりません。",
      button_label: "お問い合わせ（3〜5社の比較をお送りします）",
      confirm_title: "お問い合わせを送りますか？",
      confirm_body: "担当者へお送りします。",
      confirm_button: "送る",
      cancel_button: "やめる",
      done_message: "お問い合わせを受け付けました。担当者よりご連絡します。",
      already_done_message: "お問い合わせは受け付け済みです。担当者よりご連絡します。",
      error_message: "お問い合わせを送れませんでした。",
      retry_button_label: "別のURLで診断する",
    };
    const RED_MESSAGE = "このURLは読み取れませんでした。別のURLをお試しください。";
    const selfRow = { site: "self", label: "御社サイト", status: "blocked", text: "アクセスが制限されていて、読み取れませんでした" };
    const competitorRow = { site: "competitor", label: "競合サイト", status: "not_diagnosed", text: "診断していません" };
    const unreachable = (withInquiry = true, siteRows: object[] = [selfRow, competitorRow]) =>
      new ApiError(
        422,
        RED_MESSAGE,
        {},
        "SELF_URL_UNREACHABLE",
        null,
        "/api/lead/analyses",
        withInquiry ? { inquiry, site_rows: siteRows } : {},
      );
    const inquiryState = (overrides: Partial<ReturnType<typeof useRequestLeadInquiry>> = {}) =>
      mockUseRequestLeadInquiry.mockReturnValue({
        mutate: vi.fn(),
        isPending: false,
        isSuccess: false,
        isError: false,
        data: undefined,
        ...overrides,
      } as ReturnType<typeof useRequestLeadInquiry>);
    const withError = (error: ApiError | null) =>
      mockUseStartLeadAnalysis.mockReturnValue({
        mutate: mutateMock,
        isPending: false,
        error,
      } as unknown as ReturnType<typeof useStartLeadAnalysis>);
    const header = <h1>診断するサイトをお選びください。</h1>;

    it("フォームと見出しを隠し、1つの枠に結果の行(御社 ✕・競合 －)・案内・お問い合わせ・別のURLで診断するを出す(赤い枠は出さない)", () => {
      inquiryState();
      withError(unreachable());
      render(<LeadAnalysisForm token="abc" onStarted={vi.fn()} header={header} />);

      const box = screen.getByTestId("self-unreachable-screen");
      const rows = within(box).getAllByRole("listitem");
      expect(rows).toHaveLength(2);
      expect(rows[0]).toHaveTextContent("御社サイト");
      expect(within(rows[0]).getByRole("img", { name: "アクセスが制限されていて、読み取れませんでした" })).toHaveTextContent("✕");
      expect(rows[1]).toHaveTextContent("競合サイト");
      expect(within(rows[1]).getByRole("img", { name: "診断していません" })).toHaveTextContent("－");
      // 記号だけに頼らず、文字も並べる
      expect(within(rows[0]).getByText("アクセスが制限されていて、読み取れませんでした")).toBeInTheDocument();
      expect(within(rows[1]).getByText("診断していません")).toBeInTheDocument();

      expect(within(box).getByText(inquiry.message)).toBeInTheDocument();
      expect(screen.getByRole("button", { name: inquiry.button_label })).toBeInTheDocument();
      expect(screen.getByRole("button", { name: inquiry.retry_button_label })).toBeInTheDocument();

      expect(screen.getByTestId("lead-analysis-form-area")).not.toBeVisible();
      expect(screen.queryByRole("button", { name: "診断をはじめる" })).not.toBeInTheDocument();
      expect(screen.queryByRole("heading", { name: "診断するサイトをお選びください。" })).not.toBeInTheDocument();
      expect(screen.queryByText(RED_MESSAGE)).not.toBeInTheDocument();
      // 切り替わったことが分かるよう、枠へフォーカスを移す
      expect(box).toHaveFocus();
    });

    it("競合URLの入力が無いときは、競合の行を出さない", () => {
      inquiryState();
      withError(unreachable(true, [selfRow]));
      render(<LeadAnalysisForm token="abc" onStarted={vi.fn()} />);

      const rows = within(screen.getByTestId("self-unreachable-screen")).getAllByRole("listitem");
      expect(rows).toHaveLength(1);
      expect(rows[0]).toHaveTextContent("御社サイト");
      expect(screen.queryByText("競合サイト")).not.toBeInTheDocument();
    });

    it("確かめてから、お問い合わせのAPIへ1回送る(診断は始めない)", async () => {
      const user = userEvent.setup();
      const mutate = vi.fn();
      mutateMock.mockClear();
      inquiryState({ mutate });
      withError(unreachable());
      render(<LeadAnalysisForm token="abc" onStarted={vi.fn()} />);

      await user.click(screen.getByRole("button", { name: inquiry.button_label }));
      expect(screen.getByText(inquiry.confirm_title)).toBeInTheDocument();
      await user.click(screen.getByRole("button", { name: "送る" }));

      expect(mutate).toHaveBeenCalledTimes(1);
      expect(mockUseRequestLeadInquiry).toHaveBeenCalledWith("abc");
      expect(mutateMock).not.toHaveBeenCalled();
    });

    it("送れた・送り済み・送れなかったの表示は今までどおり", () => {
      inquiryState({ isSuccess: true, data: { data: { already_requested: false } } as never });
      withError(unreachable());
      const first = render(<LeadAnalysisForm token="abc" onStarted={vi.fn()} />);
      expect(screen.getByText(inquiry.done_message)).toBeInTheDocument();
      first.unmount();

      inquiryState({ isSuccess: true, data: { data: { already_requested: true } } as never });
      const second = render(<LeadAnalysisForm token="abc" onStarted={vi.fn()} />);
      expect(screen.getByText(inquiry.already_done_message)).toBeInTheDocument();
      second.unmount();

      inquiryState({ isError: true });
      render(<LeadAnalysisForm token="abc" onStarted={vi.fn()} />);
      expect(screen.getByText(inquiry.error_message)).toBeInTheDocument();
    });

    it("「別のURLで診断する」でフォームに戻り、入力していたURLが残っている(赤い枠も出さない)", async () => {
      const user = userEvent.setup();
      inquiryState();
      withError(null);
      const { rerender } = render(<LeadAnalysisForm token="abc" onStarted={vi.fn()} header={header} />);
      await user.type(screen.getByLabelText("貴社の採用サイト URL"), "https://blocked.example.com");
      await user.type(screen.getByLabelText("比較したい企業の採用サイト URL(任意・1件まで)"), "https://rival.example.com");
      await user.click(screen.getByRole("button", { name: "新卒採用" }));

      // 送った結果、SELF_URL_UNREACHABLE が届いた
      withError(unreachable());
      rerender(<LeadAnalysisForm token="abc" onStarted={vi.fn()} header={header} />);
      expect(screen.getByTestId("self-unreachable-screen")).toBeInTheDocument();

      await user.click(screen.getByRole("button", { name: inquiry.retry_button_label }));

      expect(screen.queryByTestId("self-unreachable-screen")).not.toBeInTheDocument();
      expect(screen.getByTestId("lead-analysis-form-area")).toBeVisible();
      expect(screen.getByRole("heading", { name: "診断するサイトをお選びください。" })).toBeInTheDocument();
      expect(screen.getByLabelText("貴社の採用サイト URL")).toHaveValue("https://blocked.example.com");
      expect(screen.getByLabelText("比較したい企業の採用サイト URL(任意・1件まで)")).toHaveValue("https://rival.example.com");
      expect(screen.getByRole("button", { name: "新卒採用" })).toHaveAttribute("aria-pressed", "true");
      expect(screen.queryByText(RED_MESSAGE)).not.toBeInTheDocument();

      // もう一度送って、また読めなければ、また専用の画面に切り替える
      withError(unreachable());
      rerender(<LeadAnalysisForm token="abc" onStarted={vi.fn()} header={header} />);
      expect(screen.getByTestId("self-unreachable-screen")).toBeInTheDocument();
    });

    it("ほかのエラーは今までどおりフォームの上に出し、専用の画面には切り替えない", () => {
      inquiryState();
      withError(new ApiError(422, "入力の内容をご確認ください。", { self_url: ["URLの形式が正しくありません。"] }, null, null, "/api/lead/analyses"));
      const first = render(<LeadAnalysisForm token="abc" onStarted={vi.fn()} header={header} />);
      expect(screen.getByText("入力の内容をご確認ください。")).toBeInTheDocument();
      expect(screen.getByRole("button", { name: "診断をはじめる" })).toBeInTheDocument();
      expect(screen.queryByTestId("self-unreachable-screen")).not.toBeInTheDocument();
      first.unmount();

      withError(new ApiError(503, "現在混み合っています。", {}, "LEAD_ANALYZER_BUSY", null, "/api/lead/analyses", { inquiry }));
      const second = render(<LeadAnalysisForm token="abc" onStarted={vi.fn()} header={header} />);
      expect(screen.getByText("現在混み合っています。")).toBeInTheDocument();
      expect(screen.queryByTestId("self-unreachable-screen")).not.toBeInTheDocument();
      second.unmount();

      // 文言が届かない(古い)応答は、今までどおり赤い枠で出す
      withError(unreachable(false));
      render(<LeadAnalysisForm token="abc" onStarted={vi.fn()} header={header} />);
      expect(screen.getByText(RED_MESSAGE)).toBeInTheDocument();
      expect(screen.queryByTestId("self-unreachable-screen")).not.toBeInTheDocument();
    });
  });
});
