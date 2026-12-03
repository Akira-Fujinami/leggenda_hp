import { api, API_URL, ApiEnvelope } from "@/lib/api-client";
import type {
  LeadAnalysisStartInput,
  LeadAnalysisStartResult,
  LeadConsultationResult,
  LeadOnboardingInput,
  LeadOnboardingResult,
  LeadProgress,
  LeadResults,
} from "@/types/lead";

/**
 * リード向け公開エンドポイント。auth:sanctumのCookieセッションではなく、
 * ワンタイムトークン(?token=、以後はlead_token Cookieへ引き継がれる)で
 * 認可される。既存のapiクライアント(CSRF Cookie取得・XSRF-TOKEN付与)を
 * そのまま再利用する ―― BFFプロキシ経由という原則は変えない。
 */
export const leadApi = {
  submitOnboarding: (input: LeadOnboardingInput) =>
    api.post<ApiEnvelope<LeadOnboardingResult>>("/api/lead/onboarding", input),

  startAnalysis: (token: string, input: LeadAnalysisStartInput) =>
    api.post<ApiEnvelope<LeadAnalysisStartResult>>(`/api/lead/analyses?token=${encodeURIComponent(token)}`, input),

  progress: (token: string, analysisId: number) =>
    api.get<ApiEnvelope<LeadProgress>>(`/api/lead/analyses/${analysisId}/progress?token=${encodeURIComponent(token)}`),

  results: (token: string, analysisId: number) =>
    api.get<ApiEnvelope<LeadResults>>(`/api/lead/analyses/${analysisId}/results?token=${encodeURIComponent(token)}`),

  requestConsultation: (token: string, analysisId: number) =>
    api.post<ApiEnvelope<LeadConsultationResult>>(
      `/api/lead/analyses/${analysisId}/consultation?token=${encodeURIComponent(token)}`,
      {},
    ),

  // 依頼DY: 自社サイトが読めず診断が無いときの「お問い合わせ(3〜5社の比較をお送りします)」。
  // 送る中身(入力URL・状態コード)はサーバーが診断の開始時に残したものを使うので、本文は空。
  requestInquiry: (token: string) =>
    api.post<ApiEnvelope<LeadConsultationResult>>(`/api/lead/inquiries?token=${encodeURIComponent(token)}`, {}),

  // ダウンロードはファイル取得(GET)のため、CSRF不要でJSクライアントを
  // 介さずブラウザから直接開ける(<a href>やwindow.open)。既存のBFFプロキシ
  // (/backend/[...path])を経由する点はJSON APIと同じにする。
  reportDownloadUrl: (token: string, analysisId: number, format: "docx" | "pdf") =>
    `${API_URL}/api/lead/analyses/${analysisId}/reports/${format}?token=${encodeURIComponent(token)}`,
};
