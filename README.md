# FriendsOfFlarum Webhooks

![License](https://img.shields.io/badge/license-MIT-blue.svg) [![Latest Stable Version](https://img.shields.io/packagist/v/fof/webhooks.svg)](https://packagist.org/packages/fof/webhooks) [![OpenCollective](https://img.shields.io/badge/opencollective-fof-blue.svg)](https://opencollective.com/fof/donate) [![Donate](https://img.shields.io/badge/donate-dsevillamartin-important.svg)](https://dsevilla.dev/donate)

A [Flarum](http://flarum.org) extension that allows you to integrate Flarum with external services via webhooks. Automatically notify Discord, Slack, and Microsoft Teams when events happen on your forum.

### Installation

Install manually with composer:

```sh
composer require fof/webhooks
```

### Updating

```sh
composer update fof/webhooks
```

### Usage

#### Add a Webhook

- Open **FoF Webhooks** in the admin panel and click **Add webhook**.
- Choose the service, and paste the **Webhook URL** it gave you.
- Turn on the events to send a message for (e.g., Discussions: Started, Posts: Posted, Users: Registered).
- Optionally, choose what to include and how messages look, then click **Add webhook**.

#### Getting Webhook URLs

#### Discord
1. Go to a Discord channel settings.
2. Select **Integrations** -> **Webhooks**.
3. Click **New Webhook**.
4. Customize the name (can be overridden by extension settings).
5. Copy the generated **Webhook URL**.

#### Slack

Refer to the official Slack documentation for more info: https://docs.slack.dev/messaging/sending-messages-using-incoming-webhooks/
1. Create a Slack app (if you don't have one) here: https://api.slack.com/apps
2. **Activate Incoming Webhooks** for your app in its settings page.
3. Click **Add New Webhook to Workspace**.
4. Select the channel to post to and authorize.
5. Copy the generated **Webhook URL**.

#### Microsoft Teams

Refer to the official Microsoft Teams documentation for more info: https://support.microsoft.com/en-us/office/create-incoming-webhooks-with-workflows-for-microsoft-teams-8ae491c7-0394-4861-ba59-055e33f75498.

1. Open **Workflows** in Teams.
2. Search for the template **Send webhook alerts to a channel**. The ones for specific people, or for people in an organization, need a sign-in that the forum doesn't have.
3. Choose the team and channel to post to, and click **Save**.
4. Copy the **webhook URL** from the workflow's details.

Microsoft shut down the older connectors in May 2026. Nothing is sent to webhooks with a connector's URL (`*.webhook.office.com`), and the admin panel says so: replace the URL with that of a workflow. The other settings of the webhook are kept.

### Delivery

Each event is delivered to each webhook on its own, so one that fails doesn't hold up or repeat the others. Messages are written in the forum's default language.

- A webhook has 5 seconds to accept the connection and 15 seconds in total to answer. To change that, up to 45 seconds, add this to `config.php`:

  ```php
  'webhooks' => [
      'connect_timeout' => 5,
      'timeout' => 15,
  ],
  ```
- Any answer other than a 2xx status, redirects included, is a failure. The last error is shown with the webhook in the admin panel, and written to the log, without the webhook's URL.
- When it can't connect, times out, or gets a 5xx or 429 status, it tries again after 30 seconds, 2 minutes, 10 minutes and 30 minutes, or later if the answer has a `Retry-After` header (an hour at most). Then it gives up, and the delivery is listed with the forum's failed jobs. Other errors aren't retried.

#### Use a queue

Retries need a queue with a worker, such as [Flarum's database queue](https://docs.flarum.org/queue) or Redis with [fof/redis](https://github.com/FriendsOfFlarum/redis), and so does delivering messages in the background. With the `sync` queue, messages are sent while the member who caused the event waits, one webhook after another, and only once: a failure is recorded, but the message is lost. The member's action always succeeds. We recommend a real queue for any forum with webhooks.

A webhook that doesn't answer keeps the worker busy until it times out, at each attempt. On a busy forum, send deliveries to a queue with its own worker, in the forum's `extend.php`, so that emails and notifications don't wait for them:

```php
(new Flarum\Extend\Queue())->route(FoF\Webhooks\Jobs\HandleEvent::class, 'webhooks'),
```

Deliveries then wait for a worker of that queue, so keep one running: `php flarum queue:work --queue=webhooks`.

### For developers

Other extensions can add events and services with `FoF\Webhooks\Extend\FoFWebhooksExtender`: `->listener()` takes an `Action`, `->adapter()` an `Adapter`.

- Messages are built in the queued job. It carries the event's own properties as they are, but the models in them are loaded again. An action can read all of them as usual. An event with a closure, or an object of a class built into PHP other than dates and enums, can't be queued; it's logged and not sent.
- A model that no longer exists when the job runs has the attributes it had at the time, except hidden attributes and those named like an email address, IP address, password, token or secret. If it was already deleted when the event happened, it has its loaded relations too. Of a deleted user, there are only the names, and possibly the join date and the discussion and comment counts.
- An event's own properties are stored in the queue. Don't put private data in them.
- An adapter should send with `$this->request()`, which turns any status other than 2xx into an exception. `$this->client` has the timeouts too. `$response->deliveryId` identifies the delivery and is the same for each retry.
- A message has the time of the event, at each retry too, unless the action sets another one with `setTimestamp()`. `$response->timestamp` is in ISO 8601 format.
- `$response->getTags()` has the names of the webhook's tags that the discussion has, or had when it was deleted, and that the webhook's audience can see.
- `FoF\Webhooks\Helpers\Text::limit()` cuts text to a service's limit without splitting characters. Escape what members wrote for the service's markup, after that.

### Links

[![OpenCollective](https://img.shields.io/badge/donate-friendsofflarum-44AEE5?style=for-the-badge&logo=open-collective)](https://opencollective.com/fof/donate) [![GitHub](https://img.shields.io/badge/donate-dsevillamartin-ea4aaa?style=for-the-badge&logo=github)](https://dsevilla.dev/donate/github)

- [Packagist](https://packagist.org/packages/fof/webhooks)
- [GitHub](https://github.com/friendsofflarum/webhooks)

An extension by [FriendsOfFlarum](https://github.com/FriendsOfFlarum).
