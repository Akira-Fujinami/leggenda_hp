"use client";

import { useState } from "react";
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
  AlertDialogTrigger,
} from "@/components/ui/alert-dialog";
import { Button } from "@/components/ui/button";
import type { LeadInquiryTexts } from "@/types/lead";

/**
 * 依頼DY: サイトが読めなかったときの「お問い合わせ(3〜5社の比較をお送りします)」ボタン。
 * B(自社サイトが読めない)は POST /api/lead/inquiries、C(競合サイトが読めない)は既存の相談リクエストの API へ送る
 * (どちらを使うかは呼び出し元が mutation として渡す)。文言はすべてバックエンドの config から届いたもの(texts)。
 * 1回だけ社内へ送る判定はバックエンド(consultation_requested_at)に任せ、画面は結果(already_requested)を出すだけ。
 */
export function ComparisonInquiry({
  texts,
  onSubmit,
  isPending,
  isError,
  result,
}: {
  texts: LeadInquiryTexts;
  onSubmit: (onDone: () => void) => void;
  isPending: boolean;
  isError: boolean;
  /** 送れたら、すでに送り済みだったかどうか。まだなら null。 */
  result: { already_requested: boolean } | null;
}) {
  const [open, setOpen] = useState(false);

  if (result) {
    return (
      <p className="font-medium" data-testid="comparison-inquiry-done">
        {result.already_requested ? texts.already_done_message : texts.done_message}
      </p>
    );
  }

  return (
    <div className="space-y-3" data-testid="comparison-inquiry">
      <p className="text-sm">{texts.message}</p>

      <AlertDialog open={open} onOpenChange={setOpen}>
        <AlertDialogTrigger render={<Button />}>{texts.button_label}</AlertDialogTrigger>
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>{texts.confirm_title}</AlertDialogTitle>
            <AlertDialogDescription>{texts.confirm_body}</AlertDialogDescription>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogCancel>{texts.cancel_button}</AlertDialogCancel>
            <AlertDialogAction disabled={isPending} onClick={() => onSubmit(() => setOpen(false))}>
              {texts.confirm_button}
            </AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>

      {isError && <p className="text-sm text-destructive">{texts.error_message}</p>}
    </div>
  );
}
