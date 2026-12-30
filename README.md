# NG WhatsApp Gateway

The WhatsApp gateway behind **NG by NovaGade**. NG Home uses it to send bill, reminder, late-fine and payment
messages to residents over WhatsApp.

It is a self-hosted service with an HTTP API and a small web dashboard (sign in with the API key). NG Home talks to it
from the Platform console: **Settings → WhatsApp messages**, where you enter this gateway's address and key and link the
phone by scanning a QR code.

## Run it on Coolify

1. In Coolify: **+ New → Resource → Git Repository (with GitHub App)**, pick this repository and the `main` branch.
2. **Build Pack:** Docker Compose. **Docker Compose Location:** `/docker-compose.coolify.yml`.
3. **Environment Variables:** set `NG_WA_API_KEY` to a long random secret (40+ characters). This is the key you enter in
   NG Home. Do not use the Lock option, so you can read it again later.
4. **Domains:** give the `ng-whatsapp` service your address with the port, for example `https://nghome-wa.novagade.in:2785`.
   In Cloudflare keep that record on **DNS only** (grey cloud).
5. Deploy. Open the address in a browser and sign in with the key to see the dashboard.

The `ng-whatsapp-data` volume holds the WhatsApp link and the database. Keep it: deleting it means scanning the QR code again.

## Disclaimer

NG WhatsApp Gateway is an independent project based on the open-source OpenWA gateway. It is not affiliated, associated,
authorized, endorsed by, or in any way officially connected with Meta Platforms, Inc., WhatsApp LLC, or any of their
subsidiaries or affiliates. "WhatsApp" and related names, marks and images are registered trademarks of their respective
owners. Use it at your own risk; you are responsible for complying with WhatsApp's terms and the law where you operate.

## Notes

- This gateway is for one-to-one **invoices, reminders and OTPs only**, never marketing. `DISABLE_BROADCAST_SENDING=true`
  (set in `docker-compose.coolify.yml`) makes the gateway refuse bulk sends and status posts with HTTP 403
  `BROADCAST_SENDING_DISABLED`. Single sends (`send-text`, `send-document`, `send-template`) still work.
- Use a **dedicated** WhatsApp number, not a personal one. WhatsApp can restrict numbers used for automation, so NG Home
  sends slowly (one message every few seconds, daytime only) and the gateway paces new numbers (`SEND_PACING_ENABLED`).
- A linked phone stays linked across restarts and redeploys while the data volume is kept and the phone is used or online
  at least every couple of weeks.
- The gateway runs in **production mode** (`NODE_ENV=production`). That makes it refuse to start if `NG_WA_API_KEY` is
  shorter than 32 characters (use 40+), and hides validation detail from API errors. NG Home calls it server to server,
  so no `CORS_ORIGINS` is needed; only the dashboard on the gateway's own address is served to a browser.
- **Sending allowance.** A first message to a resident who has not written to this number is a "cold reachout", and
  WhatsApp punishes those most. The gateway caps them per day by the number's age in days. The default here is
  `10,25,50,100,150,200,300`; change it with the Coolify variable `NG_WA_COLD_DAILY_CAP` (the last value applies from
  then on). Over the cap the gateway answers HTTP 429 `SEND_PACING_LIMITED` with `retryAfterSeconds`, so NG Home should
  queue and retry rather than treat it as a failure. Raise the numbers only as the number ages. Residents who message the
  number first are never counted.
- **Photos and files are kept for 7 days.** New ones, received or sent, are stored as files on the data volume instead of
  inside the database, and deleted after 7 days. The message and its text stay. Change the number of days with the
  Coolify variable `NG_WA_MEDIA_DAYS` (`0` keeps files forever). Fetch a file from
  `GET /api/sessions/{sessionId}/messages/{chatId}/{messageId}/media`; message lists no longer carry it inline.
- **API key pepper (optional).** `NG_WA_KEY_PEPPER` hashes stored API keys with a server-side secret. Set it before the
  very first boot or not at all: adding it to a running install locks out every key, the admin key included.
- Updating: change the code here, push to `main`, and redeploy in Coolify.

## Licence

This software is released under the MIT licence; see [LICENSE](./LICENSE). The licence notice must stay with the source.
