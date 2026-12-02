"use server";
import { redirect } from "next/navigation";
import { revalidatePath } from "next/cache";
import { db } from "@/lib/db";
import { getAdmin } from "@/lib/auth";
import { findWorkingHost, friendlyError, getSettings, isReady, parseList, sendTemplate } from "@/lib/mailbot";

const PATH = "/admin/email-bot";
// `values` are echoed back on errors: React clears a form after its action runs, so this keeps what was typed.
export type Msg = { ok?: string; error?: string; values?: Record<string, string> };
const keep = (form: FormData, ...names: string[]) => Object.fromEntries(names.map((n) => [n, String(form.get(n) ?? "")]));

async function requireAdmin() {
  if (!(await getAdmin())) redirect("/admin/login");
}

export async function connectZoho(_: Msg, form: FormData): Promise<Msg> {
  await requireAdmin();
  const s = await getSettings();
  const fromEmail = String(form.get("fromEmail") || "").trim().toLowerCase();
  const fromName = String(form.get("fromName") || "").trim();
  const typed = String(form.get("smtpPass") || "").replace(/\s+/g, "");
  const pass = typed || (fromEmail === s.fromEmail ? s.smtpPass : "");
  const values = keep(form, "fromEmail", "fromName");
  if (!/^\S+@\S+\.\S+$/.test(fromEmail)) return { error: "Enter your Zoho email address", values };
  if (!pass) return { error: "Paste the Zoho app password", values };
  const found = await findWorkingHost(fromEmail, pass);
  if (!found.host) return { error: found.error, values };
  await db.mailBotSettings.update({ where: { id: "main" }, data: { fromEmail, fromName, smtpPass: pass, smtpHost: found.host } });
  revalidatePath(PATH);
  return { ok: `Connected to Zoho (${found.host}).` };
}

export async function saveTemplate(_: Msg, form: FormData): Promise<Msg> {
  await requireAdmin();
  await getSettings();
  const subject = String(form.get("subject") || "").trim();
  const body = String(form.get("body") || "").replace(/\r\n/g, "\n").trim();
  if (!subject || !body) return { error: "Write both the subject and the message", values: keep(form, "subject", "body") };
  await db.mailBotSettings.update({ where: { id: "main" }, data: { subject, body, addUnsub: form.get("addUnsub") === "on" } });
  revalidatePath(PATH);
  return { ok: "Template saved. It will be used for every email from now on." };
}

export async function sendTest(_: Msg, form: FormData): Promise<Msg> {
  await requireAdmin();
  const s = await getSettings();
  const notReady = isReady(s);
  if (notReady) return { error: notReady };
  const to = String(form.get("to") || "").trim().toLowerCase() || s.fromEmail;
  const values = keep(form, "to");
  try {
    await sendTemplate(s, { email: to, name: "Test Name" });
    return { ok: `Test email sent to ${to}. Check that inbox (and Spam).`, values };
  } catch (e) {
    return { error: friendlyError(e instanceof Error ? e.message : String(e)), values };
  }
}

export async function addRecipients(_: Msg, form: FormData): Promise<Msg> {
  await requireAdmin();
  const day = String(form.get("day") || "");
  const values = keep(form, "list", "day");
  if (!/^\d{4}-\d{2}-\d{2}$/.test(day)) return { error: "Pick the send date", values };
  const { ok, bad } = parseList(String(form.get("list") || ""));
  if (ok.length === 0) return { error: "No email addresses found. Paste one per line.", values };
  const unsub = new Set((await db.mailBotUnsubscribe.findMany({ where: { email: { in: ok.map((r) => r.email) } } })).map((u) => u.email));
  const already = new Set(
    (await db.mailBotRecipient.findMany({ where: { day, email: { in: ok.map((r) => r.email) }, status: { in: ["queued", "sending", "sent"] } } })).map((r) => r.email),
  );
  const fresh = ok.filter((r) => !unsub.has(r.email) && !already.has(r.email));
  const last = await db.mailBotRecipient.findFirst({ where: { day }, orderBy: { position: "desc" } });
  let pos = (last?.position ?? 0) + 1;
  await db.mailBotRecipient.createMany({ data: fresh.map((r) => ({ email: r.email, name: r.name, day, position: pos++ })) });
  revalidatePath(PATH);
  const notes = [
    unsub.size ? `${unsub.size} skipped (unsubscribed)` : "",
    already.size ? `${already.size} already in that day's list` : "",
    bad.length ? `${bad.length} line(s) had no email: ${bad.slice(0, 3).join(" | ")}` : "",
  ].filter(Boolean);
  return { ok: `Added ${fresh.length} people for ${day}.${notes.length ? " " + notes.join(". ") + "." : ""}` };
}

export async function removeRecipient(form: FormData) {
  await requireAdmin();
  await db.mailBotRecipient.deleteMany({ where: { id: String(form.get("id")), status: { in: ["queued", "failed", "skipped"] } } });
  revalidatePath(PATH);
}

export async function clearWaiting(form: FormData) {
  await requireAdmin();
  await db.mailBotRecipient.deleteMany({ where: { day: String(form.get("day")), status: "queued" } });
  revalidatePath(PATH);
}

export async function retryFailed(form: FormData) {
  await requireAdmin();
  await db.mailBotRecipient.updateMany({ where: { day: String(form.get("day")), status: "failed" }, data: { status: "queued", error: null } });
  revalidatePath(PATH);
}

export async function setPaused(form: FormData) {
  await requireAdmin();
  await getSettings();
  await db.mailBotSettings.update({ where: { id: "main" }, data: { paused: form.get("paused") === "1" } });
  revalidatePath(PATH);
}
