"use client";
import { useActionState } from "react";
import { addRecipients, connectZoho, saveTemplate, sendTest, type Msg } from "@/app/admin/mailbot-actions";

function Note({ m }: { m: Msg }) {
  if (m.error) return <p className="mt-3 rounded-lg bg-red-50 p-3 text-sm text-red-700">{m.error}</p>;
  if (m.ok) return <p className="mt-3 rounded-lg bg-green-50 p-3 text-sm text-green-800">✓ {m.ok}</p>;
  return null;
}

export function ConnectForm({ fromEmail, fromName, connected }: { fromEmail: string; fromName: string; connected: boolean }) {
  const [m, action, pending] = useActionState<Msg, FormData>(connectZoho, {});
  return (
    <form action={action} className="grid gap-3 sm:grid-cols-2">
      <div><label className="label">Your Zoho email *</label><input name="fromEmail" type="email" required defaultValue={m.values?.fromEmail ?? fromEmail} className="input" placeholder="you@yourcompany.com" /></div>
      <div><label className="label">Sender name</label><input name="fromName" defaultValue={m.values?.fromName ?? fromName} className="input" placeholder="e.g. Ali from Nexora" /></div>
      <div className="sm:col-span-2">
        <label className="label">Zoho app password {connected ? "(saved; leave empty to keep it)" : "*"}</label>
        <input name="smtpPass" type="password" autoComplete="off" className="input font-mono" placeholder={connected ? "••••••••••••" : "paste the 12-letter app password"} />
      </div>
      <div className="sm:col-span-2"><button className="btn-primary" disabled={pending}>{pending ? "Checking with Zoho..." : connected ? "Save & re-check" : "Connect Zoho"}</button></div>
      <div className="sm:col-span-2"><Note m={m} /></div>
    </form>
  );
}

export function TemplateForm({ subject, body, addUnsub }: { subject: string; body: string; addUnsub: boolean }) {
  const [m, action, pending] = useActionState<Msg, FormData>(saveTemplate, {});
  return (
    <form action={action} className="space-y-3">
      <div><label className="label">Subject *</label><input name="subject" required defaultValue={m.values?.subject ?? subject} className="input" placeholder="e.g. Quick question, {first_name}" /></div>
      <div>
        <label className="label">Message *</label>
        <textarea name="body" required defaultValue={m.values?.body ?? body} rows={10} className="input font-[inherit]" placeholder={"Hi {first_name},\n\n...\n\nRegards,\nYour name"} />
        <p className="mt-1 text-xs text-slate-500">
          Optional: <code>{"{name}"}</code>, <code>{"{first_name}"}</code> and <code>{"{email}"}</code> are replaced for each person (if no name was given, it says &quot;there&quot;).
        </p>
      </div>
      <label className="flex items-center gap-2 text-sm"><input type="checkbox" name="addUnsub" defaultChecked={addUnsub} /> Add an &quot;Unsubscribe&quot; link at the bottom (recommended, keeps you out of spam)</label>
      <button className="btn-primary" disabled={pending}>{pending ? "Saving..." : "Save template"}</button>
      <Note m={m} />
    </form>
  );
}

export function TestForm({ fromEmail }: { fromEmail: string }) {
  const [m, action, pending] = useActionState<Msg, FormData>(sendTest, {});
  return (
    <form action={action} className="flex flex-wrap items-end gap-2">
      <div className="min-w-56 flex-1"><label className="label">Send a test to</label><input name="to" type="email" defaultValue={m.values?.to} className="input" placeholder={fromEmail || "your email"} /></div>
      <button className="btn-ghost" disabled={pending}>{pending ? "Sending..." : "Send test email now"}</button>
      <div className="w-full"><Note m={m} /></div>
    </form>
  );
}

export function AddListForm({ defaultDay, minDay }: { defaultDay: string; minDay: string }) {
  const [m, action, pending] = useActionState<Msg, FormData>(addRecipients, {});
  return (
    <form action={action} className="space-y-3">
      <div>
        <label className="label">Emails, one per line *</label>
        <textarea name="list" required defaultValue={m.values?.list} rows={8} className="input font-mono" placeholder={"ahmed@company.com\nSara Khan, sara@shop.pk\nBilal <bilal@gmail.com>"} />
        <p className="mt-1 text-xs text-slate-500">You can paste straight from Excel or WhatsApp. A name next to the email is optional.</p>
      </div>
      <div className="flex flex-wrap items-end gap-2">
        <div><label className="label">Send on</label><input name="day" type="date" required defaultValue={m.values?.day ?? defaultDay} min={minDay} className="input" /></div>
        <button className="btn-accent" disabled={pending}>{pending ? "Adding..." : "Add to list"}</button>
      </div>
      <Note m={m} />
    </form>
  );
}
