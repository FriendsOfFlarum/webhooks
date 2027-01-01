# FriendsOfFlarum Webhooks

![License](https://img.shields.io/badge/license-MIT-blue.svg) [![Latest Stable Version](https://img.shields.io/packagist/v/fof/webhooks.svg)](https://packagist.org/packages/fof/webhooks) [![OpenCollective](https://img.shields.io/badge/opencollective-fof-blue.svg)](https://opencollective.com/fof/donate) [![Donate](https://img.shields.io/badge/donate-dsevillamartin-important.svg)](https://dsevilla.dev/donate)

A [Flarum](http://flarum.org) extension that allows you to integrate Flarum with external services via webhooks. Automatically notify Discord, Slack, Microsoft Teams, or any other service when events happen on your forum.

### Installation

Install manually with composer:

```sh
composer require fof/webhooks
```

### Updating

On a forum with a [queue](#use-a-queue), let it empty before updating: deliveries that version 2.0 queued for webhooks that only get what guests can see are dropped after the update.

Discord webhooks with the URL of another service start to send messages. Version 2.0 kept them but sent nothing, and the admin panel says that their URL isn't valid. Delete any that you don't want before updating.

```sh
composer update fof/webhooks
php flarum migrate
php flarum cache:clear
```

If the forum has a [queue](#use-a-queue), its workers have to restart to use the new version. Clearing the cache makes them stop after their current job: start them again, unless a process manager or the scheduler does that.

### Usage

#### Add a Webhook

- Open **FoF Webhooks** in the admin panel and click **Add webhook**.
- Choose the service, and paste the **Webhook URL** it gave you.
- Turn on the events to send a message for (e.g., Discussions: Started, Posts: Posted, Users: Registered).
- Optionally, choose what to include and how messages look, then click **Add webhook**.

There are events for discussions that are locked or unlocked, stickied or unstickied, and given other tags while the Lock, Sticky and Tags extensions are enabled. A new discussion isn't announced as tagged: its tags come with it.

Messages to Discord, Slack and Microsoft Teams can include usernames, display names, avatars and the text of posts, also with `flarum/gdpr`, so the service you choose receives personal data.

#### Getting Webhook URLs

#### Discord
1. Go to a Discord channel settings.
2. Select **Integrations** -> **Webhooks**.
3. Click **New Webhook**.
4. Customize the name (can be overridden by extension settings).
5. Copy the generated **Webhook URL**.

Other services that accept Discord's format work too, at any `http://` or `https://` address. The admin panel shows a warning with such a webhook, in case the URL is a mistake. URLs of Discord itself have to start with `https://`.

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

#### Any other service

Choose **JSON (generic)** to send events as data to a service of your own, or any other that accepts it. Any `https://` address works. See [JSON payloads](#json-payloads).

#### Choose who can read along

The **Visibility** of a webhook decides what it sends:

- **Only what guests can see**: nothing about content that guests can't open.
- **Everything admins can see**: also hidden and deleted content, and what awaits approval. Not content that being an admin doesn't give access to, such as private discussions of an extension that lets only their participants in, even if an admin is one of them.

Both are checked when something happens, and again when the message is sent.

A webhook with **Tags** only sends messages about discussions and posts with one of them. While the Tags extension is disabled, it sends nothing about discussions and posts, until the extension is enabled again or you remove the restriction from the webhook. Messages about users and groups don't depend on tags. When the tags of a discussion change, the ones it has afterwards count: a webhook for **Support** is told when a discussion is moved there, and when one that stays there gets or loses another tag, but not when one leaves.

Messages about changed tags only mention the tags that the webhook's audience can see, and aren't sent if only others changed. A webhook that only gets what guests can see isn't told that a discussion was moved from where guests couldn't open it, as that would reveal that it was somewhere else. It also isn't told about a discussion moved to such a place. It gets to know who locked, stickied or tagged a discussion if the forum's own post about it is there for guests to see. The forum deletes that post when the same person undoes the change right away.

Messages use the current names of members, also when a delivery is tried again after someone was renamed or anonymized. When someone's account is erased with `flarum/gdpr`, the message about it doesn't say whose it was.

### Delivery

Each event is delivered to each webhook on its own, so one that fails doesn't hold up or repeat the others. Messages are written in the forum's default language.

- A webhook has 5 seconds to accept the connection and 15 seconds in total to answer. With the `sync` queue, for which members wait, it has 2 and 5 seconds. To change that for either, up to 45 seconds, add this to `config.php`:

  ```php
  'webhooks' => [
      'connect_timeout' => 5,
      'timeout' => 15,
  ],
  ```
- Any answer other than a 2xx status, redirects included, is a failure. The last error is shown with the webhook in the admin panel, and written to the log, without the webhook's URL.
- When it can't connect, times out, or gets a 5xx or 429 status, it tries again after 30 seconds, 2 minutes, 10 minutes and 30 minutes, or later if the answer has a `Retry-After` header (an hour at most). Then it gives up, and the delivery is listed with the forum's failed jobs. Other errors aren't retried.
- A failed job keeps what was queued, which can include the name of someone whose account was erased since. `php flarum queue:failed` lists the failed jobs, `php flarum queue:forget <id>` deletes one, and `php flarum queue:flush` deletes them all, also those of other extensions.

#### Use a queue

Retries need a queue with a worker, such as [Flarum's database queue](https://docs.flarum.org/queue) or Redis with [fof/redis](https://github.com/FriendsOfFlarum/redis), and so does delivering messages in the background. With the `sync` queue, messages are sent while the member who caused the event waits, one webhook after another, and only once: a failure is recorded, but the message is lost. The admin panel says so too. The member's action always succeeds. We recommend a real queue for any forum with webhooks.

A webhook that doesn't answer keeps the worker busy until it times out, at each attempt. On a busy forum, send deliveries to a queue with its own worker, in the forum's `extend.php`, so that emails and notifications don't wait for them:

```php
(new Flarum\Extend\Queue())->route(FoF\Webhooks\Jobs\HandleEvent::class, 'webhooks'),
```

Deliveries then wait for a worker of that queue, so keep one running: `php flarum queue:work --queue=webhooks`.

### JSON payloads

A **JSON (generic)** webhook sends a `POST` request with an `application/json` body for each event.

#### Headers

| Header | Value |
|---|---|
| `X-Flarum-Event` | The name of the event, as in the body |
| `X-Flarum-Delivery` | The ID of the delivery, as in the body |
| `X-Flarum-Signature-256` | Only when the webhook has a signing secret: `sha256=` and the HMAC-SHA256 of the body, in lowercase hexadecimal |
| `User-Agent` | `Flarum-Webhooks/<version> (+<forum URL>)` |

#### Verify the signature

Anyone who knows the receiver's address can send it a request. Set a **signing secret** on the webhook and in the receiver, which can then tell which requests are the forum's:

1. Take the body as it arrived, byte for byte. Parsing the JSON and encoding it again gives other bytes.
2. Calculate its HMAC-SHA256 with the secret as the key.
3. Compare that with the header in constant time, such as with PHP's `hash_equals()`. Refuse the request if they differ, or the header is missing.

```php
$body = file_get_contents('php://input');
$expected = 'sha256='.hash_hmac('sha256', $body, $secret);

if (!hash_equals($expected, $_SERVER['HTTP_X_FLARUM_SIGNATURE_256'] ?? '')) {
    http_response_code(401);
    exit;
}

$payload = json_decode($body, true);
```

The format is that of GitHub's `X-Hub-Signature-256`, so code that checks those works with the name of this header.

A secret has 16 to 255 ASCII characters. The admin panel can generate one. It can be replaced or removed there, but not read again. Like the webhook's URL and the forum's mail password, it's stored in the database as it is, because the forum needs it to sign: keep backups of the database private.

#### Handle each delivery once

A delivery can arrive more than once, for example when the receiver accepted it but its answer got lost. Each attempt has the same `delivery`, so keep the IDs you have handled and ignore repeated ones. The ID is part of the signed body, unlike the header. Each webhook has an ID of its own for the same event. Deliveries can also arrive in another order than the events happened; `occurred_at` says when that was.

An attempt describes posts as they are when it's sent, so the body can differ from an earlier one if something was edited in between. Attempts are only repeated with a [queue](#use-a-queue): with the `sync` queue, a delivery that fails is lost.

Answer with a 2xx status as soon as the delivery is stored, and do the work afterwards.

#### Body

| Field | Type | |
|---|---|---|
| `version` | integer | The version of this format, now `1`. New fields, events and values can be added without a new version, so ignore what you don't know. Anything else that changes gets a new version. |
| `event` | string | The name of the event. One that another extension adds can be a PHP class name, such as `Acme\Shop\Event\Sold`. |
| `delivery` | string | A UUID |
| `occurred_at` | string | When it happened, in UTC (`2026-03-04T05:06:07Z`). For new discussions and posts, when they were written. |
| `forum` | object | `url` and `title` |
| `discussion`, `post`, `user`, `group` | object | What the event is about, see below |
| `message` | object | For events that other extensions add: `title`, `url` and `text`, each a string or null |
| `previous` | object or null | What was renamed or tagged, with the old values. Null for webhooks that only get what guests can see, except for the title of a discussion if they can see it there, and its tags. |
| `actor` | user or null | Who did it. For a new user, the user. Null if it wasn't a user, or, for webhooks that only get what guests can see, if guests can't see who it was. For a renamed discussion, that's when they can't see the old title, and for one that was locked, unlocked, stickied, unstickied or tagged, when they can't see the forum's post about it. Also null for someone erased since. |
| `extensions` | object | What other extensions add, by extension ID, or `local` for the forum's own `extend.php`. Left out if there is nothing. |

Only the objects of the event are there:

| Event | Objects |
|---|---|
| `discussion.started` | `discussion`, `post` (what it was started with, or null if that's gone) |
| `discussion.renamed` | `discussion`, `previous` (`title`) |
| `discussion.hidden`, `discussion.restored`, `discussion.deleted` | `discussion` |
| `discussion.locked`, `discussion.unlocked`, `discussion.stickied`, `discussion.unstickied` | `discussion` |
| `discussion.tagged` | `discussion` with its new `tags`, `previous` (`tags`) |
| `post.posted`, `post.revised`, `post.hidden`, `post.restored`, `post.deleted`, `post.approved` | `discussion`, `post` |
| `user.registered`, `user.deleted` | `user` |
| `user.renamed` | `user`, `previous` (`username`) |
| `group.created`, `group.deleted` | `group` |
| `group.renamed` | `group`, `previous` (`name_singular` and `name_plural`, which can be null) |

- The first post of a discussion comes with `discussion.started`, not as `post.posted`.
- A webhook that only gets what guests can see isn't told that a post had to be approved. When it is, and the webhook is subscribed to approvals, it gets `discussion.started` or `post.posted`.
- Such a webhook gets nothing about content that guests can't see. When something is hidden, guests no longer see it, so it isn't told about that either.
- `previous.tags` has the slugs of the tags the discussion had, as far as the webhook's audience can see them. Compare them with `discussion.tags` to know what changed. Those that were deleted before the delivery are left out, except old ones for webhooks that get everything admins can see.
- Email addresses and IP addresses are never part of these objects. Usernames and display names are, also with `flarum/gdpr`, which lists usernames as personal data: treat what you receive accordingly.

`discussion`:

| Field | Type | |
|---|---|---|
| `id` | integer | |
| `title` | string | At the time of the event, or for webhooks that only get what guests can see, at the time of the delivery |
| `slug` | string or null | As in the URL and the forum's API. Null if the discussion was deleted. |
| `url` | string or null | Null if the discussion was deleted |
| `tags` | array of strings or null | The slugs of all its tags that the webhook's audience can see. Null unless **Include the tags** is on and the Tags extension is enabled. `discussion.tagged` always has them, as they were right after that change. |
| `first_post_id` | integer or null | Null if the first post was deleted, or the webhook's audience can't see it |

`post`:

| Field | Type | |
|---|---|---|
| `id` | integer | |
| `number` | integer or null | Its position in the discussion. Imported posts may not have one. |
| `type` | string | `comment`, or for what the forum adds itself, for example `discussionRenamed` |
| `url` | string or null | Null if the post was deleted |
| `is_first` | boolean | Whether it's the first post of the discussion |
| `content` | string or null | Cut off with `...` after the **Maximum post length** of the webhook. Null if it isn't a comment, or was deleted before the delivery. For `post.deleted`, webhooks that get everything admins can see still have it. |
| `content_format` | string | `raw` for what the author wrote, with its markup, or `plain` with **Send posts as plain text** |

`user` and `actor`:

| Field | Type | |
|---|---|---|
| `id` | integer | |
| `username` | string or null | Null if the user was erased with `flarum/gdpr` |
| `display_name` | string or null | Null if the user was erased with `flarum/gdpr` |
| `url` | string or null | Null if the user was deleted |

Names are those at the time of the delivery, so for someone renamed since the event, the new ones. While `flarum/gdpr` is enabled, a user whose account was deleted between the event and the delivery counts as erased. A `user.renamed` that is still to be delivered when the user is erased or anonymized is dropped, and later ones of an anonymized account aren't sent.

`group`:

| Field | Type | |
|---|---|---|
| `id` | integer | |
| `name_singular` | string | |
| `name_plural` | string | |

As with the title of a discussion, they are those at the time of the event, or for webhooks that only get what guests can see, at the time of the delivery.

#### Examples

A request for a new reply, as it's sent, signed with the secret `it-is-a-secret-to-everybody`. To try out a receiver, use this body without a line break at the end.

```http
POST /webhooks/flarum HTTP/1.1
Host: receiver.example.com
Content-Type: application/json
User-Agent: Flarum-Webhooks/2.1.0 (+https://forum.example.com)
X-Flarum-Event: post.posted
X-Flarum-Delivery: 4f893ff8-e062-4c19-b051-7a9b297c73c8
X-Flarum-Signature-256: sha256=54da664fc841ccf2dc7e716bfffd340dfba6b85ef951404af7648d85d15f9e03
Content-Length: 669

{"version":1,"event":"post.posted","delivery":"4f893ff8-e062-4c19-b051-7a9b297c73c8","occurred_at":"2026-12-29T23:12:14Z","forum":{"url":"https:\/\/forum.example.com","title":"Example Forum"},"discussion":{"id":7,"title":"Welcome to the forum","slug":"7-welcome-to-the-forum","url":"https:\/\/forum.example.com\/d\/7-welcome-to-the-forum","tags":["general"],"first_post_id":17},"post":{"id":18,"number":2,"type":"comment","url":"https:\/\/forum.example.com\/d\/7-welcome-to-the-forum\/2","is_first":false,"content":"Hello, I am **Alice**.","content_format":"raw"},"actor":{"id":4,"username":"alice","display_name":"alice","url":"https:\/\/forum.example.com\/u\/alice"}}
```

The same body, formatted:

```json
{
  "version": 1,
  "event": "post.posted",
  "delivery": "4f893ff8-e062-4c19-b051-7a9b297c73c8",
  "occurred_at": "2026-12-29T23:12:14Z",
  "forum": {
    "url": "https://forum.example.com",
    "title": "Example Forum"
  },
  "discussion": {
    "id": 7,
    "title": "Welcome to the forum",
    "slug": "7-welcome-to-the-forum",
    "url": "https://forum.example.com/d/7-welcome-to-the-forum",
    "tags": [
      "general"
    ],
    "first_post_id": 17
  },
  "post": {
    "id": 18,
    "number": 2,
    "type": "comment",
    "url": "https://forum.example.com/d/7-welcome-to-the-forum/2",
    "is_first": false,
    "content": "Hello, I am **Alice**.",
    "content_format": "raw"
  },
  "actor": {
    "id": 4,
    "username": "alice",
    "display_name": "alice",
    "url": "https://forum.example.com/u/alice"
  }
}
```

A renamed discussion:

```json
{
  "version": 1,
  "event": "discussion.renamed",
  "delivery": "05428779-8311-4baf-b5f6-2c41d0bff920",
  "occurred_at": "2026-12-29T23:12:19Z",
  "forum": {
    "url": "https://forum.example.com",
    "title": "Example Forum"
  },
  "discussion": {
    "id": 7,
    "title": "Welcome! Say hello",
    "slug": "7-welcome-say-hello",
    "url": "https://forum.example.com/d/7-welcome-say-hello",
    "tags": [
      "general"
    ],
    "first_post_id": 17
  },
  "previous": {
    "title": "Welcome to the forum"
  },
  "actor": {
    "id": 1,
    "username": "admin",
    "display_name": "admin",
    "url": "https://forum.example.com/u/admin"
  }
}
```

A discussion moved from one tag to another:

```json
{
  "version": 1,
  "event": "discussion.tagged",
  "delivery": "0d0f3c52-6c0e-4f0e-9a57-2b8f4c1d7e36",
  "occurred_at": "2027-01-01T20:15:42Z",
  "forum": {
    "url": "https://forum.example.com",
    "title": "Example Forum"
  },
  "discussion": {
    "id": 7,
    "title": "Welcome! Say hello",
    "slug": "7-welcome-say-hello",
    "url": "https://forum.example.com/d/7-welcome-say-hello",
    "tags": [
      "introductions"
    ],
    "first_post_id": 17
  },
  "previous": {
    "tags": [
      "general"
    ]
  },
  "actor": {
    "id": 1,
    "username": "admin",
    "display_name": "admin",
    "url": "https://forum.example.com/u/admin"
  }
}
```

A new user:

```json
{
  "version": 1,
  "event": "user.registered",
  "delivery": "b525c168-4ecc-46c1-8b4d-b22557ed148b",
  "occurred_at": "2026-12-29T23:12:08Z",
  "forum": {
    "url": "https://forum.example.com",
    "title": "Example Forum"
  },
  "user": {
    "id": 4,
    "username": "alice",
    "display_name": "alice",
    "url": "https://forum.example.com/u/alice"
  },
  "actor": {
    "id": 4,
    "username": "alice",
    "display_name": "alice",
    "url": "https://forum.example.com/u/alice"
  }
}
```

A new group:

```json
{
  "version": 1,
  "event": "group.created",
  "delivery": "b6b7d5ba-f536-4b1a-a675-dc1cde3e3d9c",
  "occurred_at": "2026-12-29T23:12:24Z",
  "forum": {
    "url": "https://forum.example.com",
    "title": "Example Forum"
  },
  "group": {
    "id": 7,
    "name_singular": "Helper",
    "name_plural": "Helpers"
  },
  "actor": {
    "id": 1,
    "username": "admin",
    "display_name": "admin",
    "url": "https://forum.example.com/u/admin"
  }
}
```

### For developers

Other extensions can add events and services with `FoF\Webhooks\Extend\FoFWebhooksExtender`: `->listener()` takes an `Action`, `->adapter()` an `Adapter`.

- Messages are built in the queued job. It carries the event's own properties as they are, but the models in them are loaded again. An action can read all of them as usual. An event with a closure, or an object of a class built into PHP other than dates and enums, can't be queued; it's logged and not sent.
- A model that no longer exists when the job runs has only some of the attributes it had at the time of the event:
  - If it was deleted after the event, a discussion has its `title`, `first_post_id` and `created_at`; a post its `discussion_id`, `number`, `type`, `user_id` and `created_at`; a user the `username`, display name and `joined_at`; and a group its names, `color` and `icon`. All of them have their ID.
  - If it was already deleted when the event happened, it has its attributes and loaded relations. Of a user, there are only the names, and possibly the join date and the discussion and comment counts.
  - Of a user erased with `flarum/gdpr`, there is only the ID: the `username` is null, and the `display_name` empty. While that extension is enabled, any user deleted after the event counts as erased.
  - Models of other extensions have their attributes in both cases, and their loaded relations if they were already deleted.
  - Hidden attributes, and those named like an email address, IP address, password, token or secret, are always left out.
- An event's own properties are stored in the queue. Don't put private data in them.
- An adapter should send with `$this->request()`, which turns any status other than 2xx into an exception. `$this->client` has the timeouts too, also the shorter ones for the `sync` queue. `$response->deliveryId` identifies the delivery and is the same for each retry.
- An adapter whose `isValidURL()` also accepts URLs of other services than its own can return `false` for those from `isExpectedURL()`: messages are sent, and the admin panel shows a warning.
- A message has the time of the event, at each retry too, unless the action sets another one with `setTimestamp()`. `$response->timestamp` is in ISO 8601 format.
- `$response->getTags()` has the names of the webhook's tags that the discussion has, or had when it was deleted, and that the webhook's audience can see.
- For **JSON (generic)** webhooks, an event has the name its action sets with `$response->setEventName('shop.sold')`. Start it with the name of your extension. Without one, it's the event's PHP class, for example `Acme\Shop\Event\Sold`. The payload has a `message` object with the `title`, `url` and `text` (each can be null) the action set, and the `actor` is its author. Like the messages for other services, it's sent as the action wrote it: the action decides what guests' webhooks get, and leaves out personal data.
- `->payload()` adds data to those webhooks' payloads, for any event, under `extensions.<ID of your extension>`:

  ```php
  (new FoFWebhooksExtender())
      ->payload(function (Response $response, Webhook $webhook): ?array {
          $discussion = $response->event->discussion ?? null;

          return $discussion ? ['is_locked' => $discussion->is_locked] : null;
      }),
  ```

  The callback can also be the name of an invokable class. Leave out what guests can't see if `$webhook->asGuest()`, and personal data in any case. Fields named like an email address, IP address, password, token or secret are removed, and while `flarum/gdpr` is enabled, those that extensions declared to it as personal data. If the callback fails, that is logged, and the event is sent without its data. Receivers rely on what you add, so keep its names and meaning too.
- An adapter that builds its own body can send it with `$this->post($url, $body, $headers)`, byte for byte.
- `FoF\Webhooks\Helpers\Text::limit()` cuts text to a service's limit without splitting characters. Escape what members wrote for the service's markup, after that.

### Links

[![OpenCollective](https://img.shields.io/badge/donate-friendsofflarum-44AEE5?style=for-the-badge&logo=open-collective)](https://opencollective.com/fof/donate) [![GitHub](https://img.shields.io/badge/donate-dsevillamartin-ea4aaa?style=for-the-badge&logo=github)](https://dsevilla.dev/donate/github)

- [Packagist](https://packagist.org/packages/fof/webhooks)
- [GitHub](https://github.com/friendsofflarum/webhooks)

An extension by [FriendsOfFlarum](https://github.com/FriendsOfFlarum).
