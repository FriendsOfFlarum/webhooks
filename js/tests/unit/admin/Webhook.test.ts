import { bootstrap, onRequest, pushWebhook, reset, webhookData, writes } from '../../helpers';

beforeAll(bootstrap);
beforeEach(reset);

test('overlapping saves wait for each other, so a late response or rollback cannot restore old values', async () => {
  const saved: Record<string, unknown> = {};
  onRequest(async ({ body }) => {
    // The first one takes the longest, and fails.
    if (body.attributes.url) {
      await new Promise((resolve) => setTimeout(resolve, 20));
      return { status: 500 };
    }

    return { body: { data: webhookData('1', Object.assign(saved, body.attributes)) } };
  });

  const webhook = pushWebhook();
  const url = webhook.save({ url: 'https://example.invalid/new' });
  const name = webhook.save({ name: 'Bot' });

  await expect(url).rejects.toMatchObject({ status: 500 });
  await name;

  expect(writes().map(({ body }) => Object.keys(body.attributes))).toEqual([['url'], ['name']]);
  expect(webhook.name()).toBe('Bot');
  expect(webhook.url()).toBe('https://example.invalid/1');
});

test('reads missing and numeric IDs', () => {
  expect(pushWebhook('1', { groupId: 1, tagId: null }).groupId()).toBe('1');
  expect(pushWebhook('1', { groupId: null }).groupId()).toBeNull();
  expect(pushWebhook('1', { tagId: null }).tags()).toEqual([]);
});
