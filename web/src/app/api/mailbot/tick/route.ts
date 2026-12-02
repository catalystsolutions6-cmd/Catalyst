import { tick } from "@/lib/mailbot";

// Called about once a minute by the scheduler (.github/workflows/email-bot.yml).
// Safe to call by anyone: it sends at most one email and only within the bot's own rules.
export const dynamic = "force-dynamic";
export const maxDuration = 60;

async function handle() {
  try {
    return Response.json(await tick());
  } catch (e) {
    console.error("mailbot tick", e);
    return Response.json({ done: false, message: "Server error, will retry" }, { status: 500 });
  }
}

export const GET = handle;
export const POST = handle;
