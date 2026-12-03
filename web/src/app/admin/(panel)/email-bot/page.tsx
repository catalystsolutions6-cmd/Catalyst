import { db } from "@/lib/db";
import { PageTitle, Stat } from "@/components/admin";
import { AddListForm, ConnectForm, TemplateForm, TestForm } from "@/components/MailBotForms";
import { getSettings, isReady, nextSendTime, pktDayAfter, pktNow, pktTime } from "@/lib/mailbot";
import { clearWaiting, removeRecipient, retryFailed, setPaused } from "../../mailbot-actions";

const badge: Record<string, string> = {
  queued: "bg-amber-100 text-amber-800",
  sending: "bg-sky-100 text-sky-800",
  sent: "bg-green-100 text-green-800",
  failed: "bg-red-100 text-red-700",
  skipped: "bg-slate-200 text-slate-700",
};
const label: Record<string, string> = { queued: "waiting", sending: "sending", sent: "sent", failed: "failed", skipped: "skipped" };

export default async function EmailBotPage() {
  const s = await getSettings();
  const { day: today, hour } = pktNow();
  const weekAgo = new Date(`${today}T00:00:00Z`);
  weekAgo.setUTCDate(weekAgo.getUTCDate() - 7);
  const rows = await db.mailBotRecipient.findMany({
    where: { OR: [{ day: { gte: weekAgo.toISOString().slice(0, 10) } }, { status: "queued" }] },
    orderBy: [{ day: "desc" }, { position: "asc" }],
    take: 1000,
  });
  const days = [...new Set(rows.map((r) => r.day))];
  const todayRows = rows.filter((r) => r.day <= today);
  const waitingNow = todayRows.filter((r) => r.status === "queued").length;
  const sentToday = rows.filter((r) => r.status === "sent" && r.sentAt && pktNow(r.sentAt).day === today).length;
  const notReady = isReady(s);
  const defaultDay = hour < s.startHour ? today : pktDayAfter(today);

  let status = "";
  if (s.paused) status = "Paused: nothing will be sent until you resume.";
  else if (notReady) status = `Not ready: ${notReady}.`;
  else if (waitingNow === 0) status = `Ready. Add emails and they go out from ${s.startHour}:00 AM on their date, one every ${s.gapMinutes} minutes.`;
  else if (hour < s.startHour) status = `${waitingNow} waiting. Sending starts today at ${s.startHour}:00 AM (Pakistan time).`;
  else if (hour >= s.endHour) status = `${waitingNow} waiting. Sending hours are over; they go out tomorrow from ${s.startHour}:00 AM.`;
  else {
    const next = nextSendTime(s);
    status = `Sending now: ${waitingNow} waiting, next email around ${pktTime(next)}. All done around ${pktTime(new Date(next.getTime() + (waitingNow - 1) * s.gapMinutes * 60000))}.`;
  }

  return (
    <div className="space-y-6">
      <PageTitle
        right={
          <form action={setPaused}>
            <input type="hidden" name="paused" value={s.paused ? "0" : "1"} />
            <button className={s.paused ? "btn-accent" : "btn-ghost"}>{s.paused ? "▶ Resume bot" : "⏸ Pause bot"}</button>
          </form>
        }
      >
        Email bot
      </PageTitle>

      <div className={`rounded-xl border p-4 text-sm ${s.paused || notReady ? "border-amber-200 bg-amber-50 text-amber-900" : "border-green-200 bg-green-50 text-green-900"}`}>
        <b>{status}</b>
        <div className="mt-1 text-xs opacity-80">
          Every day at {s.startHour}:00 AM Pakistan time the bot sends your template to that day&apos;s list, one person every {s.gapMinutes} minutes, from your Zoho Mail. Sent emails appear in your Zoho &quot;Sent&quot; folder and replies come to your Zoho inbox.
        </div>
      </div>

      <div className="grid gap-4 sm:grid-cols-3">
        <Stat label="Sent today" value={sentToday} />
        <Stat label="Waiting (today)" value={waitingNow} />
        <Stat label="Zoho" value={s.smtpHost ? "Connected" : "Not connected"} sub={s.fromEmail || undefined} />
      </div>

      <div className="grid gap-6 xl:grid-cols-2">
        <div className="card p-5">
          <h2 className="mb-1 text-lg font-bold">1. Add today&apos;s emails</h2>
          <p className="mb-4 text-sm text-slate-500">Paste the list each day. Each address gets the template once.</p>
          <AddListForm defaultDay={defaultDay} minDay={today} />
        </div>
        <div className="card p-5">
          <h2 className="mb-1 text-lg font-bold">2. Email template</h2>
          <p className="mb-4 text-sm text-slate-500">Write it once. Change it any time.</p>
          <TemplateForm subject={s.subject} body={s.body} addUnsub={s.addUnsub} />
          <div className="mt-5 border-t pt-4"><TestForm fromEmail={s.fromEmail} /></div>
        </div>
      </div>

      <div className="card p-5">
        <h2 className="mb-1 text-lg font-bold">3. Zoho Mail connection</h2>
        <p className="mb-4 text-sm text-slate-500">Use an app password from Zoho (Settings → Security → App Passwords), not your normal password.</p>
        <ConnectForm fromEmail={s.fromEmail} fromName={s.fromName} connected={!!s.smtpHost} />
      </div>

      {days.map((d) => {
        const list = rows.filter((r) => r.day === d);
        const count = (st: string) => list.filter((r) => r.status === st).length;
        return (
          <div key={d} className="card overflow-x-auto">
            <div className="flex flex-wrap items-center justify-between gap-2 border-b p-4">
              <div>
                <b>{d === today ? "Today" : d === pktDayAfter(today) ? "Tomorrow" : d}</b>
                <span className="ml-2 text-sm text-slate-500">{list.length} people · {count("sent")} sent · {count("queued")} waiting{count("failed") ? ` · ${count("failed")} failed` : ""}</span>
              </div>
              <div className="flex gap-2">
                {count("failed") > 0 && <form action={retryFailed}><input type="hidden" name="day" value={d} /><button className="btn-ghost !py-1.5">Retry failed</button></form>}
                {count("queued") > 0 && <form action={clearWaiting}><input type="hidden" name="day" value={d} /><button className="btn-ghost !py-1.5 text-red-600">Remove waiting</button></form>}
              </div>
            </div>
            <table className="w-full text-sm">
              <tbody>
                {list.map((r) => (
                  <tr key={r.id} className="border-t first:border-t-0">
                    <td className="p-3"><div className="font-medium">{r.email}</div>{r.name && <div className="text-xs text-slate-500">{r.name}</div>}</td>
                    <td className="p-3"><span className={`rounded-full px-2.5 py-0.5 text-xs font-semibold ${badge[r.status]}`}>{label[r.status]}</span></td>
                    <td className="p-3 text-xs text-slate-500">{r.sentAt ? pktTime(r.sentAt) : r.error || ""}</td>
                    <td className="p-3 text-right">
                      {r.status !== "sent" && r.status !== "sending" && (
                        <form action={removeRecipient}><input type="hidden" name="id" value={r.id} /><button className="text-xs text-red-600 hover:underline">Remove</button></form>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        );
      })}
    </div>
  );
}
