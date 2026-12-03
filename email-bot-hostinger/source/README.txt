EMAIL BOT (Zoho Mail) - for billing.catsols.com on Hostinger

1. Upload emailbot.zip into the folder of billing.catsols.com (Hostinger -> File Manager) and Extract it.
2. Open https://billing.catsols.com/emailbot/ and choose a password for the page.
3. Connect Zoho with an app password (accounts.zoho.com -> Security -> App Passwords).
4. Hostinger hPanel -> Advanced -> Cron Jobs -> Custom: paste the command shown on the bot page, every minute (* * * * *).

Every day from 10:00 AM Pakistan time it sends the saved template to that day's list, one email every 5 minutes, until 9 PM.
Data (settings, lists) is kept in emailbot/data (protected). Needs PHP 8.0+ with pdo_sqlite (default on Hostinger).
