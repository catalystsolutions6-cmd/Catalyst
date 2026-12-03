import { db } from "@/lib/db";
import { getSettings, unsubToken } from "@/lib/mailbot";
import { timingSafeEqual } from "crypto";

export const dynamic = "force-dynamic";

async function valid(email: string, t: string) {
  if (!email || !t) return false;
  const s = await getSettings();
  const a = Buffer.from(unsubToken(s.secret, email));
  const b = Buffer.from(t);
  return a.length === b.length && timingSafeEqual(a, b);
}

async function unsubscribe(form: FormData) {
  "use server";
  const email = String(form.get("e") || "").toLowerCase();
  if (await valid(email, String(form.get("t") || ""))) {
    await db.mailBotUnsubscribe.upsert({ where: { email }, update: {}, create: { email } });
    await db.mailBotRecipient.updateMany({ where: { email, status: "queued" }, data: { status: "skipped", error: "Unsubscribed" } });
  }
  const { redirect } = await import("next/navigation");
  redirect(`/unsubscribe?done=1`);
}

export default async function Page({ searchParams }: { searchParams: Promise<{ e?: string; t?: string; done?: string }> }) {
  const { e = "", t = "", done } = await searchParams;
  const email = e.toLowerCase();
  const box = "mx-auto mt-24 max-w-md rounded-xl border border-slate-200 bg-white p-8 text-center";
  if (done) return <div className={box}><h1 className="text-xl font-bold">You are unsubscribed</h1><p className="mt-2 text-slate-600">You will not get these emails again.</p></div>;
  if (!(await valid(email, t))) return <div className={box}><h1 className="text-xl font-bold">Link not valid</h1><p className="mt-2 text-slate-600">Please use the unsubscribe link from the email.</p></div>;
  return (
    <div className={box}>
      <h1 className="text-xl font-bold">Unsubscribe</h1>
      <p className="mt-2 text-slate-600">Stop sending emails to <b>{email}</b>?</p>
      <form action={unsubscribe} className="mt-6">
        <input type="hidden" name="e" value={email} />
        <input type="hidden" name="t" value={t} />
        <button className="btn-primary">Yes, unsubscribe me</button>
      </form>
    </div>
  );
}
