import { bootstrap, onRequest, pushWebhook, reset, webhookData, writes } from '../../helpers';

beforeAll(bootstrap);
beforeEach(reset);

test('overlapping saves wait for each other, so a late response or rollback cannot restore old values', async () => {
  onRequest(async ({ body }) => {
    if (body.attributes.url) {
      await new Promise((resolve) => setTimeout(resolve, 20));
      return { status: 500 };
    }

    return { body: { data: webhookData('1', body.attributes) } };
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
  expect(pushWebhook('1', { tagId: [5] }).tagId()).toEqual(['5']);
});
