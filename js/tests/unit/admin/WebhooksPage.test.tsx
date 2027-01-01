import { jest } from '@jest/globals';
import app from 'flarum/admin/app';
import { extend } from 'flarum/common/extend';

import WebhookListItem from '../../../src/admin/components/WebhookListItem';
import WebhooksPage from '../../../src/admin/components/WebhooksPage';
import type Webhook from '../../../src/admin/models/Webhook';
import { bootstrap, mount, onRequest, pushWebhook, requests, reset, settle, STARTED, tagData, unmount, webhookData, writes } from '../../helpers';

beforeAll(bootstrap);

const { actionItems } = WebhookListItem.prototype;

let webhooks: ReturnType<typeof webhookData>[];

const api = ({ url }: any): any => ({ body: { data: url.endsWith('/tags') ? [tagData('5', 'News')] : webhooks } });

beforeEach(() => {
  reset();
  webhooks = [webhookData('1'), webhookData('2', { service: 'slack', name: 'Bot', tagId: ['5'] })];
  onRequest(api);
});

afterEach(() => {
  unmount();
  jest.restoreAllMocks();
  WebhookListItem.prototype.actionItems = actionItems;
});

const open = async (tab?: string) => {
  const page = mount(() => <WebhooksPage id="fof-webhooks" tab={tab} />);
  await settle();

  return page;
};

const ids = (page: Element) => Array.from(page.querySelectorAll('[data-webhook-id]')).map((item) => item.getAttribute('data-webhook-id'));
const item = (page: Element, id = '1') => page.querySelector(`[data-webhook-id="${id}"]`)!;
const notice = (page: Element) => page.querySelector('.WebhooksSection-queueNotice');
const addButton = (page: Element) => page.querySelector<HTMLElement>('.WebhooksSection-actions button')!;

describe('the list', () => {
  test('opens first, with only the webhooks the API returned', async () => {
    pushWebhook('99');

    expect(ids(await open())).toEqual(['1', '2']);
  });

  test('a failed load shows an error, and trying again recovers', async () => {
    onRequest((request) => (request.url.endsWith('/fof-webhooks') ? { status: 500 } : api(request)));
    const page = await open();

    expect(page.querySelector('.LoadingIndicator')).toBeNull();
    expect(addButton(page)).toBeNull();

    onRequest(api);
    page.querySelector<HTMLElement>('.WebhooksSection-loadError button')!.click();
    await settle();

    expect(ids(page)).toEqual(['1', '2']);
    expect(page.querySelector('.WebhooksSection-loadError')).toBeNull();
  });

  test('says how many tags there are when they fail to load', async () => {
    onRequest((request) => (request.url.endsWith('/tags') ? { status: 500 } : api(request)));
    const page = await open();

    expect(ids(page)).toEqual(['1', '2']);
    expect(item(page, '2').textContent).toContain('webhooks.tags_text');
    expect(item(page, '2').textContent).not.toContain('errors.tag_invalid');
  });

  test('knows tags another admin added or deleted since the last visit', async () => {
    onRequest(({ url }) => ({ body: { data: url.endsWith('/tags') ? [tagData('7', 'Old')] : webhooks } }));
    await open();
    unmount();
    webhooks = [webhookData('1', { tagId: ['6'] }), webhookData('2', { tagId: ['7'] })];
    onRequest(({ url }) => ({ body: { data: url.endsWith('/tags') ? [tagData('6', 'Fresh')] : webhooks } }));
    const page = await open();

    expect(item(page).querySelector('.TagsLabel')!.textContent).toBe('Fresh');
    expect(item(page).querySelector('.Alert')).toBeNull();
    expect(item(page, '2').querySelector('.Alert')!.textContent).toContain('errors.tag_invalid');
  });

  test('does not call a tag deleted that a save brought in', async () => {
    const page = await open();
    pushWebhook('1', { tagId: ['77'] });
    m.redraw.sync();

    expect(item(page).textContent).toContain('webhooks.tags_text');
    expect(item(page).querySelector('.Alert')).toBeNull();
  });

  test('without Tags, none are requested or shown', async () => {
    (flarum.extensions as any) = {};
    const page = await open();

    expect(requests.map(({ url }) => url)).toEqual([expect.stringMatching(/fof-webhooks$/)]);
    expect(item(page).textContent).not.toContain('any_tag_text');
    expect(item(page, '2').textContent).toContain('errors.tag_disabled');
  });

  test('offers to add the first webhook', async () => {
    webhooks = [];
    const page = await open();

    expect(page.textContent).toContain('webhooks.empty_text');
    expect(addButton(page)).not.toBeNull();
  });

  test('an added webhook appears in it, with the notice about the queue', async () => {
    webhooks = [];
    const page = await open();
    expect(notice(page)).toBeNull();

    const show = jest.spyOn(app.modal, 'show').mockResolvedValue();
    addButton(page).click();
    const { oncreated } = show.mock.calls[0][1] as { oncreated: (webhook: Webhook) => void };
    oncreated(pushWebhook('8'));
    oncreated(pushWebhook('9'));
    m.redraw.sync();

    expect(ids(page)).toEqual(['8', '9']);
    expect(notice(page)).not.toBeNull();
  });
});

describe('the notice about the queue', () => {
  afterEach(() => {
    app.data.queueDriver = 'sync';
  });

  test.each([
    ['sync', true],
    [undefined, true],
    ['database', false],
    ['redis', false],
  ])('with the queue driver %s', async (driver, shown) => {
    app.data.queueDriver = driver as string;
    const page = await open();

    expect(notice(page) !== null).toBe(shown);
    if (shown) expect(notice(page)!.textContent).toContain('notices.sync_queue');
  });

  test('can be extended', async () => {
    const { noticeItems } = WebhooksPage.prototype;
    extend(WebhooksPage.prototype, 'noticeItems', (items) => items.remove('syncQueue'));

    expect(notice(await open())).toBeNull();
    WebhooksPage.prototype.noticeItems = noticeItems;
  });
});

describe('a webhook', () => {
  test('shows what it is, without its whole URL', async () => {
    webhooks = [webhookData('1', { name: 'Bot', url: 'https://example.invalid/api/webhooks/very-secret-token' })];
    const page = await open();

    expect(item(page).querySelector('h4')!.textContent).toMatch(/^Bot \(.*discord\)$/);
    expect(item(page).querySelector('.WebhookListItem-url')!.textContent).toBe('example.invalid/…-token');
  });

  test.each([
    ['its URL', 'Oops (https://example.invalid/topic)', 'Oops (example.invalid/…ic)'],
    ['one it had before', 'Oops (https://old.invalid/api/webhooks/very-secret-token)', 'Oops (old.invalid/…-token)'],
    ['one that is cut off', 'Oops https://example.invalid/api/webhooks/very-sec', 'Oops example.invalid/…ry-sec'],
  ])('an error does not give away %s', async (_, error, shown) => {
    webhooks = [webhookData('1', { url: 'https://example.invalid/topic', error })];
    const trans = jest.spyOn(app.translator, 'trans');
    const page = await open();

    expect(item(page).querySelector('.WebhookListItem-url')!.textContent).toBe('example.invalid/…ic');
    expect(trans).toHaveBeenCalledWith('fof-webhooks.admin.errors.delivery_failed', { error: shown });
  });

  test('cannot be edited or deleted while a save is unanswered', async () => {
    const page = await open();
    const editButton = () => item(page).querySelector<HTMLElement>('button')!;
    const deleteButton = () => item(page).querySelector<HTMLButtonElement>('.Button--danger')!;
    const confirm = jest.spyOn(app, 'confirm').mockResolvedValue(false);
    const show = jest.spyOn(app.modal, 'show').mockResolvedValue();
    let answer!: () => void;
    onRequest(() => new Promise((resolve) => (answer = () => resolve({ status: 500 }))));
    const saving = app.store
      .getById<Webhook>('fof-webhooks', '1')!
      .save({ groupId: 1 })
      .catch(() => {});
    await settle();
    editButton().click();
    expect(show).not.toHaveBeenCalled();
    deleteButton().click();
    expect(confirm).not.toHaveBeenCalled();

    answer();
    await saving;
    await settle();
    editButton().click();
    expect(show).toHaveBeenCalledTimes(1);
    deleteButton().click();
    expect(confirm).toHaveBeenCalledTimes(1);
  });

  test('its tags are shown', async () => {
    expect(item(await open(), '2').querySelector('.TagsLabel')!.textContent).toBe('News');
  });

  test.each([
    ['no events', { events: [] }, 'webhooks.no_events_text'],
    ['only events that are gone', { events: ['Gone\\Event\\Fired'] }, 'webhooks.unavailable_events_text'],
    ['settings its service refuses', { isValid: false }, 'errors.config_invalid'],
    ["a URL that isn't its service's", { hasExpectedUrl: false }, 'webhooks.unexpected_url_text'],
    ['a service that is gone', { service: 'acme' }, 'errors.service_not_found'],
    ['a failed delivery', { error: 'Unknown' }, 'errors.delivery_failed'],
    ['a deleted tag', { tagId: ['404'] }, 'errors.tag_invalid'],
  ])('with %s says so', async (_, attributes, message) => {
    webhooks = [webhookData('1', attributes)];

    expect(item(await open()).querySelector('.Alert')!.textContent).toContain(message);
  });

  test.each([
    ['settings its service refuses', { isValid: false }],
    ['a service that is gone', { service: 'acme' }],
  ])("with %s doesn't say that messages are sent", async (_, attributes) => {
    webhooks = [webhookData('1', { hasExpectedUrl: false, ...attributes })];

    expect(item(await open()).textContent).not.toContain('webhooks.unexpected_url_text');
  });

  test('counts only the events it can send', async () => {
    webhooks = [webhookData('1', { events: ['Gone\\Event\\Fired'] }), webhookData('2', { events: ['Gone\\Event\\Fired', STARTED] })];
    const trans = jest.spyOn(app.translator, 'trans');
    const page = await open();

    expect(trans).toHaveBeenCalledWith('fof-webhooks.admin.webhooks.events_text', { count: 0 });
    expect(trans).toHaveBeenCalledWith('fof-webhooks.admin.webhooks.events_text', { count: 1 });
    expect(trans).not.toHaveBeenCalledWith('fof-webhooks.admin.webhooks.events_text', { count: 2 });
    expect(item(page).className).toContain('--paused');
    expect(item(page, '2').className).not.toContain('--paused');
  });

  test('its buttons say which webhook they are for', async () => {
    const page = await open();
    const trans = jest.spyOn(app.translator, 'trans');
    m.redraw.sync();

    ['edit', 'delete'].forEach((action) =>
      expect(trans).toHaveBeenCalledWith(`fof-webhooks.admin.webhooks.${action}_a11y_label`, { name: expect.stringMatching(/^Bot .*example\.invalid/) })
    );
    item(page)
      .querySelectorAll('button')
      .forEach((button) => expect(button.getAttribute('aria-label')).toContain('_a11y_label'));
  });

  test('another extension can add a button', async () => {
    extend(WebhookListItem.prototype, 'actionItems', (items) => {
      items.add('acme', <button className="acme-action" />, 15);
    });

    expect((await open()).querySelectorAll('.WebhookListItem-actions .acme-action')).toHaveLength(2);
  });
});

describe('deleting', () => {
  const remove = (page: Element) => item(page).querySelector<HTMLElement>('.Button--danger')!.click();

  test.each([
    ['confirmed', true, { status: 204 }, ['2']],
    ['cancelled', false, { status: 204 }, ['1', '2']],
    ['failed', true, { status: 500 }, ['1', '2']],
    ['already deleted by another admin', true, { status: 404 }, ['2']],
  ])('%s', async (_, confirmed, reply, left) => {
    jest.spyOn(app, 'confirm').mockResolvedValue(confirmed);
    const page = await open();
    onRequest(() => reply);
    remove(page);
    await settle();

    expect(ids(page)).toEqual(left);
    expect(!!app.store.getById('fof-webhooks', '1')).toBe(left.includes('1'));
    expect(writes()).toHaveLength(confirmed ? 1 : 0);
  });

  test.each([
    ['the next webhook', '1', '2'],
    ['the one before, after the last', '2', '1'],
  ])('moves the focus to %s', async (_, id, next) => {
    jest.spyOn(app, 'confirm').mockResolvedValue(true);
    const page = await open();
    onRequest(() => ({ status: 204 }));
    const button = item(page, id).querySelector<HTMLElement>('.Button--danger')!;
    button.focus();
    button.click();
    await settle();

    expect(document.activeElement).toBe(item(page, next).querySelector('button'));
  });

  test('moves the focus to adding one after the only one, unless it is elsewhere by then', async () => {
    jest.spyOn(app, 'confirm').mockResolvedValue(true);
    const page = await open();
    onRequest(() => ({ status: 204 }));
    addButton(page).focus();
    remove(page);
    await settle();
    expect(document.activeElement).toBe(addButton(page));

    item(page, '2').querySelector<HTMLElement>('.Button--danger')!.focus();
    item(page, '2').querySelector<HTMLElement>('.Button--danger')!.click();
    await settle();
    expect(document.activeElement).toBe(addButton(page));
  });

  test('cannot be edited meanwhile, and goes away even if the page was opened again', async () => {
    jest.spyOn(app, 'confirm').mockResolvedValue(true);
    const page = await open();
    let answer!: () => void;
    onRequest((request) => (request.method === 'GET' ? api(request) : new Promise((resolve) => (answer = () => resolve({ status: 204 })))));
    remove(page);
    await settle();
    expect(item(page).querySelector<HTMLButtonElement>('button')!.disabled).toBe(true);
    unmount();

    const reopened = await open();
    expect(ids(reopened)).toEqual(['1', '2']);
    answer();
    await settle();
    expect(ids(reopened)).toEqual(['2']);
  });
});

test('the debug setting has a tab of its own', async () => {
  const page = await open('settings');

  expect(page.querySelector('.SettingsSection')!.textContent).toContain('sections.troubleshooting.label');
  expect(page.querySelector('.SettingsSection .Checkbox--switch')).not.toBeNull();
  expect(ids(page)).toEqual([]);
});
