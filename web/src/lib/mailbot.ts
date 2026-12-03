/* Email bot: sends one saved template to a daily list of people through the owner's Zoho Mail.
   A scheduler (GitHub Actions, see .github/workflows/email-bot.yml) calls /api/mailbot/tick about
   once a minute. Each call sends at most ONE email, and only when:
     - it is between startHour and endHour Pakistan time,
     - at least gapMinutes have passed since the last email,
     - someone is waiting in the list for today (or an earlier day).
   So calling the tick more often can never send faster or earlier than the rules allow. */
import { createHmac, randomBytes } from "crypto";
import nodemailer from "nodemailer";
import { db } from "./db";

const PKT_OFFSET = 5 * 60 * 60 * 1000; // Pakistan is UTC+5 all year (no daylight saving)

export function pktNow(now = new Date()) {
  const p = new Date(now.getTime() + PKT_OFFSET);
  return { day: p.toISOString().slice(0, 10), hour: p.getUTCHours(), minute: p.getUTCMinutes() };
}

export function pktDayAfter(day: string) {
  const d = new Date(`${day}T00:00:00Z`);
  d.setUTCDate(d.getUTCDate() + 1);
  return d.toISOString().slice(0, 10);
}

/** Format a Date as "10:35 AM" in Pakistan time. */
export function pktTime(d: Date) {
  const p = new Date(d.getTime() + PKT_OFFSET);
  let h = p.getUTCHours();
  const m = String(p.getUTCMinutes()).padStart(2, "0");
  const ap = h >= 12 ? "PM" : "AM";
  h = h % 12 || 12;
  return `${h}:${m} ${ap}`;
}

export async function getSettings() {
  const s = await db.mailBotSettings.findUnique({ where: { id: "main" } });
  if (s && s.secret) return s;
  return db.mailBotSettings.upsert({
    where: { id: "main" },
    update: { secret: randomBytes(24).toString("base64url") },
    create: { id: "main", secret: randomBytes(24).toString("base64url") },
  });
}

export type Settings = Awaited<ReturnType<typeof getSettings>>;

/** Earliest time the next email can go (ignores the start hour). */
export function nextSendTime(s: Settings) {
  const now = Date.now();
  return new Date(s.lastSendAt ? Math.max(now, s.lastSendAt.getTime() + s.gapMinutes * 60000) : now);
}

// Zoho has a few SMTP servers depending on the account type and data centre. We try them in order.
export const ZOHO_HOSTS = [
  "smtppro.zoho.com", // business / organisation accounts (custom domain)
  "smtp.zoho.com", // personal accounts
  "smtppro.zoho.in",
  "smtp.zoho.in",
  "smtppro.zoho.eu",
  "smtp.zoho.eu",
  "smtppro.zoho.com.au",
  "smtp.zoho.com.au",
];

function transport(host: string, user: string, pass: string) {
  // Tests can point at a local server: MAILBOT_SMTP_TEST="127.0.0.1:2525"
  const test = process.env.NODE_ENV !== "production" ? process.env.MAILBOT_SMTP_TEST : undefined;
  if (test) {
    const [h, p] = test.split(":");
    return nodemailer.createTransport({ host: h, port: Number(p), secure: false, ignoreTLS: true, auth: { user, pass } });
  }
  return nodemailer.createTransport({
    host,
    port: 465,
    secure: true,
    auth: { user, pass },
    connectionTimeout: 15000,
    greetingTimeout: 15000,
    socketTimeout: 30000,
  });
}

/** Log in to Zoho with these details. Returns the server that worked, or a friendly error. */
export async function findWorkingHost(user: string, pass: string): Promise<{ host?: string; error?: string }> {
  let lastErr = "";
  for (const host of ZOHO_HOSTS) {
    try {
      await transport(host, user, pass).verify();
      return { host };
    } catch (e) {
      lastErr = e instanceof Error ? e.message : String(e);
    }
  }
  return { error: friendlyError(lastErr) };
}

export function friendlyError(msg: string) {
  if (/535|auth|credentials|Invalid login/i.test(msg))
    return "Zoho did not accept the email + app password. Check the address, make a new app password, and paste it without spaces. (Zoho's Forever Free plan does not allow sending from apps; it needs a paid plan such as Mail Lite.)";
  if (/timeout|ETIMEDOUT|ECONNREFUSED|ENOTFOUND/i.test(msg)) return "Could not reach Zoho's mail server. Try again in a minute.";
  if (/550|554|blocked|limit|exceeded/i.test(msg)) return `Zoho refused the email (often a sending limit or blocked account): ${msg.slice(0, 200)}`;
  return msg.slice(0, 300);
}

export function unsubToken(secret: string, email: string) {
  return createHmac("sha256", secret).update(email.toLowerCase()).digest("base64url").slice(0, 22);
}

function siteUrl() {
  const u = process.env.SITE_URL || (process.env.VERCEL_PROJECT_PRODUCTION_URL ? `https://${process.env.VERCEL_PROJECT_PRODUCTION_URL}` : "http://localhost:3000");
  return u.replace(/\/$/, "");
}

export function unsubLink(s: Settings, email: string) {
  return `${siteUrl()}/unsubscribe?e=${encodeURIComponent(email)}&t=${unsubToken(s.secret, email)}`;
}

const esc = (t: string) => t.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;");

export function fill(t: string, r: { email: string; name?: string | null }) {
  const name = r.name?.trim() || "";
  return t
    .replace(/\{\s*name\s*\}/gi, name || "there")
    .replace(/\{\s*first_?name\s*\}/gi, name.split(/\s+/)[0] || "there")
    .replace(/\{\s*email\s*\}/gi, r.email);
}

/** Send the saved template to one person. Throws on failure. */
export async function sendTemplate(s: Settings, r: { email: string; name?: string | null }) {
  const subject = fill(s.subject, r);
  const text = fill(s.body, r);
  const link = unsubLink(s, r.email);
  const footerText = s.addUnsub ? `\n\n--\nDon't want these emails? Unsubscribe: ${link}` : "";
  const html =
    `<div style="font-family:Arial,sans-serif;font-size:14px;line-height:1.6;color:#111">${esc(text).replace(/\n/g, "<br>")}</div>` +
    (s.addUnsub
      ? `<p style="margin-top:28px;font-family:Arial,sans-serif;font-size:12px;color:#888">Don't want these emails? <a href="${esc(link)}" style="color:#888">Unsubscribe</a></p>`
      : "");
  await transport(s.smtpHost, s.fromEmail, s.smtpPass).sendMail({
    from: s.fromName ? { name: s.fromName, address: s.fromEmail } : s.fromEmail,
    to: r.name ? { name: r.name, address: r.email } : r.email,
    subject,
    text: text + footerText,
    html,
    headers: s.addUnsub ? { "List-Unsubscribe": `<${link}>` } : undefined,
  });
}

export function isReady(s: Settings) {
  if (!s.fromEmail || !s.smtpPass || !s.smtpHost) return "Zoho is not connected yet";
  if (!s.subject.trim() || !s.body.trim()) return "The email template is empty";
  return null;
}

/** Parse a pasted list: one person per line, "email" or "Name, email" or "email, Name" or "Name <email>". */
export function parseList(text: string) {
  const ok: { email: string; name: string | null }[] = [];
  const bad: string[] = [];
  const seen = new Set<string>();
  for (const raw of text.split(/[\n;]+/)) {
    const line = raw.trim();
    if (!line) continue;
    const m = line.match(/[A-Z0-9._%+'-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i);
    if (!m) {
      bad.push(line);
      continue;
    }
    const email = m[0].toLowerCase();
    if (seen.has(email)) continue;
    seen.add(email);
    const name = line.replace(m[0], "").replace(/[<>,\t"]/g, " ").replace(/\s+/g, " ").trim() || null;
    ok.push({ email, name });
  }
  return { ok, bad };
}

export type TickResult = { done: boolean; message: string; sent?: string; failed?: string };

/** One scheduler step. Sends at most one email. */
export async function tick(now = new Date()): Promise<TickResult> {
  const s = await getSettings();
  const { day, hour } = pktNow(now);
  if (s.paused) return { done: true, message: "Bot is paused" };
  const notReady = isReady(s);
  if (notReady) return { done: true, message: notReady };
  if (hour < s.startHour) return { done: false, message: `Waiting for ${s.startHour}:00 Pakistan time` };
  if (hour >= s.endHour) return { done: true, message: "Sending hours are over for today" };

  // Anything stuck in "sending" for 10+ minutes (a crash mid-send) is marked failed, never re-sent twice.
  await db.mailBotRecipient.updateMany({
    where: { status: "sending", updatedAt: { lt: new Date(now.getTime() - 10 * 60000) } },
    data: { status: "failed", error: "Stopped while sending; check your Zoho Sent folder" },
  });

  const waiting = await db.mailBotRecipient.count({ where: { status: "queued", day: { lte: day } } });
  if (waiting === 0) return { done: true, message: "Nothing left to send today" };

  // Take the "send slot" atomically, so two calls at the same moment can't both send.
  const gapAgo = new Date(now.getTime() - s.gapMinutes * 60000 + 5000); // 5 s tolerance for scheduler jitter
  const slot = await db.mailBotSettings.updateMany({
    where: { id: "main", OR: [{ lastSendAt: null }, { lastSendAt: { lte: gapAgo } }] },
    data: { lastSendAt: now },
  });
  if (slot.count === 0) return { done: false, message: `Waiting for the ${s.gapMinutes}-minute gap (${waiting} left)` };

  for (;;) {
    const next = await db.mailBotRecipient.findFirst({
      where: { status: "queued", day: { lte: day } },
      orderBy: [{ day: "asc" }, { position: "asc" }, { createdAt: "asc" }],
    });
    if (!next) return { done: true, message: "Nothing left to send today" };
    const claimed = await db.mailBotRecipient.updateMany({ where: { id: next.id, status: "queued" }, data: { status: "sending" } });
    if (claimed.count === 0) continue;

    if (await db.mailBotUnsubscribe.findUnique({ where: { email: next.email } })) {
      await db.mailBotRecipient.update({ where: { id: next.id }, data: { status: "skipped", error: "Unsubscribed" } });
      continue; // skipping costs no gap, try the next person now
    }
    try {
      await sendTemplate(s, next);
      await db.mailBotRecipient.update({ where: { id: next.id }, data: { status: "sent", sentAt: new Date(), error: null } });
      return { done: waiting - 1 === 0, message: `Sent to ${next.email} (${waiting - 1} left)`, sent: next.email };
    } catch (e) {
      const error = friendlyError(e instanceof Error ? e.message : String(e));
      await db.mailBotRecipient.update({ where: { id: next.id }, data: { status: "failed", error } });
      return { done: waiting - 1 === 0, message: `Failed for ${next.email}: ${error}`, failed: next.email };
    }
  }
}
