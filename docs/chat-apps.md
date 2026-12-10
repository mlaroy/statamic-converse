# Chat apps

How to connect Slack, Telegram or Teams, and how chat accounts are linked to Statamic users. Back to the [README](../README.md).

Set up the platform with Converse, add its connection to your bot, and connect each person's account once.

## Connecting a Slack app, step by step

1. **Use a real queue.** In `.env`, set `QUEUE_CONNECTION=database`, then start a worker in its own terminal with `php artisan queue:work`. Keep it running; the bot only replies while it is.
2. **Give your site a public HTTPS address.** On a live site, that's its normal URL. Locally, run `herd share` (or Expose or ngrok) and copy the `https://` address it prints. Keep it running too.
3. **Get a Slack configuration token.** At [api.slack.com/apps](https://api.slack.com/apps), under **Your App Configuration Tokens**, click **Generate Token** for your workspace and copy the access token (it starts with `xoxe.`). It expires after 12 hours, and Converse doesn't save it.
4. **Run Converse's setup:** `php artisan converse:setup slack --bot=assistant` (use your bot's name).
   - Paste the configuration token and agree to create the app. Don't also click "Create an App" on Slack's site; the command has already done it.
   - When it shows the install link, open it and install the app to your workspace. Then, on the app's **OAuth & Permissions** page, copy the **Bot User OAuth Token** (`xoxb-…`) and paste it into the terminal.
   - When it asks for the public URL, paste the address from step 2.
   - It writes `SLACK_BOT_TOKEN` and `SLACK_WEBHOOK_SECRET` to `.env`, and points Slack's events and button clicks at `<your-url>/converse/assistant/slack`.
5. **Add Slack to your bot** in `routes/bot.php`, with the middleware that asks people to connect first:

   ```php
   Converse::agent('assistant', SiteAssistant::class)
       ->connections(['cp', 'terminal', 'slack'])
       ->middleware(RequireLinkedAccount::class);
   ```

6. **Restart the queue worker** (Ctrl+C, then `php artisan queue:work` again), so it picks up the new Slack settings.
7. **Connect your account.** Sign in to the control panel in your browser. In Slack, send the bot a direct message. It replies with a **Connect account** button. Click it, check the details on the page, and click **Connect**. From then on, the bot acts as you.
8. **Try it.** Ask "What pages are on the site?", then something that changes content, such as "Unpublish the About page". You'll get **Approve** and **Reject** buttons; nothing changes until you click Approve.

If your local share address changes (free tunnels do), run `php artisan converse:setup slack --bot=assistant` again and keep the existing app; it updates the addresses.

## Telegram and Teams

Telegram and Teams follow the same pattern with `converse:setup telegram` or `converse:setup teams`. See the [Converse docs](https://github.com/laravel/converse) for their details.

## How accounts are matched

A Slack or Telegram user isn't a Statamic user, so the add-on resolves them through Converse's [linked accounts](https://github.com/laravel/converse). Each person connects their chat account once; after that, the bot acts as their Statamic user, with their permissions, like anywhere else. Unconnected chat users are refused, and the bot says why. The tools only work in direct messages with the bot unless you turn on `STATAMIC_CONVERSE_CHANNELS`.

To ask people to connect before anything else, add Converse's `RequireLinkedAccount` middleware to your bot. It skips the control panel chat and the terminal, where the user is already known:

```php
use Laravel\Converse\Accounts\RequireLinkedAccount;

Converse::agent('assistant', SiteAssistant::class)
    ->connections(['cp', 'slack'])
    ->middleware(RequireLinkedAccount::class);
```

An unconnected Slack user then gets a **Connect account** button. It opens a page on your site. If they aren't signed in, it sends them to the control panel login first and back afterwards. The page shows the chat account's platform, username and account id, and warns people not to continue with a link someone else sent them. They confirm, and they're connected.

## Linked accounts page

Each person can see the chat accounts linked to their own Statamic user, and unlink any of them, on the **Linked accounts** page. To get there, open **Tools → Assistant** and click **Linked accounts** at the top of the chat, or go straight to `/cp/converse/accounts`.

The page lists each linked account's platform, display name, username, account id and when it was connected. Unlinking takes effect immediately: the next message from that chat account gets the **Connect account** button again. People only ever see their own links, and the page needs the same "Use the Converse assistant" permission as the chat. When a user is deleted, their links are removed automatically.

This works with Statamic's default flat-file users and with [database users](https://statamic.dev/tips/storing-users-in-a-database). Converse can only link to an Eloquent model, so for a flat-file user the add-on links a small `StatamicAccount` record holding their user id (table `statamic_converse_accounts`). Database users link their real model. If you link some other model, give it a `toStatamicUser()` method.

The add-on registers the connect page for you. To use your own, call `Converse::linkAccountView()` in your app's service provider.

## Good to know for chat apps

- **Restart the queue worker after changing `.env`.** A running worker keeps the settings it started with. A common symptom: Slack replies fail with `not_authed` because the worker started before the Slack token was added.
- **Chat apps need a public HTTPS address.** Slack and the others send messages to your site, so `*.test` sites can't receive them. Locally, share the site with `herd share`, Expose or ngrok. Free share addresses usually change each time they start, so the chat app's settings need updating when that happens.
- **Direct messages only, by default.** In Slack or Teams channels, several people's messages can merge into one request, so the tools only work in DMs with the bot. Set `STATAMIC_CONVERSE_CHANNELS=true` to allow channels.
- **Two names for the same person.** In Slack, the bot acts as whoever linked that Slack account. A shared Slack login means a shared Statamic user, so link personal accounts only.
- **Converse's chat app drivers, with three small fixes.** Slack, Teams and Telegram still run on Converse's own drivers. The add-on registers thin subclasses of them (with `ConverseManager::extend()`) that change three things: in Slack, a button click in a direct message counts as a direct message (Converse 1.1 doesn't mark it, so Approve and Reject would fail) and files Slack serves through a redirect download; in all three, approval cards show tool arguments as `STATAMIC_CONVERSE_CARD_ARGUMENTS` says. If your app also extends one of these drivers, only the last one registered is used, so extend the add-on's class (`Cascadia\StatamicConverse\Support\SlackDriver`, `Support\Drivers\TeamsDriver` or `Support\Drivers\TelegramDriver`) to keep both.
