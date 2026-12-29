import { jest } from '@jest/globals';
import app from 'flarum/admin/app';
import { extend } from 'flarum/common/extend';

import SettingsListItem from '../../../src/admin/components/SettingsListItem';
import WebhooksPage from '../../../src/admin/components/WebhooksPage';
import {
  bootstrap,
  change,
  input,
  invalid,
  mount,
  onRequest,
  pushWebhook,
  requests,
  reset,
  settle,
  tagData,
  unmount,
  webhookData,
  writes,
} from '../../helpers';

beforeAll(bootstrap);

const { controlItems } = SettingsListItem.prototype;

let webhooks: ReturnType<typeof webhookData>[];

/** The API with everything working, for tests to override parts of. */
const api = ({ method, url, body }: any): any => {
  if (method === 'GET') return { body: { data: url.endsWith('/tags') ? [tagData('5', 'News')] : webhooks } };
  if (method === 'POST') return { status: 201, body: { data: webhookData('9', { ...body.attributes, events: [] }) } };
  if (method === 'DELETE') return { status: 204 };

  return { body: { data: webhookData(body.id, body.attributes) } };
};

beforeEach(() => {
  reset();
  webhooks = [webhookData('1'), webhookData('2', { service: 'slack', tagId: ['5'] })];
  onRequest(api);
});

afterEach(() => {
  unmount();
  jest.restoreAllMocks();
  SettingsListItem.prototype.controlItems = controlItems;
});

const open = async () => {
  const page = mount(() => <WebhooksPage id="fof-webhooks" />);
  await settle();

  return page;
};

const rows = (page: Element) => Array.from(page.querySelectorAll('[data-webhook-id]')).map((row) => row.getAttribute('data-webhook-id'));
const createForm = (page: Element) => page.querySelector<HTMLFormElement>('.Webhooks--create')!;
const submit = (form: Element) => {
  const event = new Event('submit', { bubbles: true, cancelable: true });
  form.dispatchEvent(event);

  return event;
};

describe('loading', () => {
  test('lists only the webhooks the API returned', async () => {
    pushWebhook('99');

    expect(rows(await open())).toEqual(['1', '2']);
  });

  test('a failed load shows an error, and trying again recovers', async () => {
    onRequest((request) => (request.url.endsWith('/fof-webhooks') ? { status: 500 } : api(request)));
    const page = await open();

    expect(page.querySelector('.LoadingIndicator')).toBeNull();
    expect(page.querySelector('.Webhooks-loadError')).not.toBeNull();

    onRequest(api);
    page.querySelector<HTMLElement>('.Webhooks-loadError button')!.click();
    await settle();

    expect(rows(page)).toEqual(['1', '2']);
    expect(page.querySelector('.Webhooks-loadError')).toBeNull();
  });

  test('webhooks can be managed when the tags fail to load, but their tags cannot be changed', async () => {
    onRequest((request) => (request.url.endsWith('/tags') ? { status: 500 } : api(request)));
    const page = await open();

    expect(rows(page)).toEqual(['1', '2']);
    expect(createForm(page)).not.toBeNull();
    expect(page.querySelector<HTMLButtonElement>('.Webhook-tags')!.disabled).toBe(true);
    expect(page.textContent).toContain('errors.tags_load_failed');
    expect(page.textContent).not.toContain('errors.tag_invalid');
  });

  test('without Tags, no tags are requested or offered', async () => {
    (flarum.extensions as any) = {};
    const page = await open();

    expect(requests.map(({ url }) => url)).toEqual([expect.stringMatching(/fof-webhooks$/)]);
    expect(page.querySelector('.Webhook-tags')).toBeNull();
    expect(page.querySelector('[data-webhook-id="2"]')!.textContent).toContain('errors.tag_disabled');
  });
});

describe('adding', () => {
  test('submits the form without leaving the page, once', async () => {
    const page = await open();
    input(createForm(page).querySelector('.Webhook-url'), 'https://example.invalid/new');

    expect(submit(createForm(page)).defaultPrevented).toBe(true);
    submit(createForm(page));
    await settle();

    expect(writes()).toHaveLength(1);
    expect(writes()[0].body.attributes).toEqual({ service: 'discord', url: 'https://example.invalid/new' });
    expect(rows(page)).toEqual(['1', '2', '9']);
    expect(createForm(page).querySelector<HTMLInputElement>('.Webhook-url')!.value).toBe('');
  });

  test('a refused webhook keeps what was typed and says why', async () => {
    const page = await open();
    onRequest(() => invalid('url', 'Not a webhook URL.'));
    input(createForm(page).querySelector('.Webhook-url'), 'https://example.invalid/new');
    submit(createForm(page));
    await settle();

    const url = createForm(page).querySelector<HTMLInputElement>('.Webhook-url')!;

    expect(url.value).toBe('https://example.invalid/new');
    expect(url.getAttribute('aria-invalid')).toBe('true');
    expect(document.getElementById(url.getAttribute('aria-describedby')!)!.textContent).toBe('Not a webhook URL.');
    expect(rows(page)).toEqual(['1', '2']);
  });
});

describe('a row', () => {
  const row = (page: Element) => page.querySelector('[data-webhook-id="1"]')!;
  const url = (page: Element) => row(page).querySelector<HTMLInputElement>('.Webhook-url')!;

  test('saves a changed URL', async () => {
    const page = await open();
    change(url(page), 'https://example.invalid/changed');
    await settle();

    expect(writes()[0].body.attributes).toEqual({ url: 'https://example.invalid/changed' });
    expect(url(page).value).toBe('https://example.invalid/changed');
  });

  test.each([
    ['refused', invalid('url', 'Not a webhook URL.')],
    ['failed', { status: 500 }],
  ])('a %s save goes back to the saved URL', async (_, reply) => {
    const page = await open();
    onRequest(() => reply);
    change(url(page), 'https://example.invalid/rejected');
    await settle();

    expect(url(page).value).toBe('https://example.invalid/1');
    expect(row(page).textContent!.includes('Not a webhook URL.')).toBe(reply.status === 422);
  });

  test('a redraw does not undo what is being typed', async () => {
    const page = await open();
    input(url(page), 'https://example.invalid/typ');
    m.redraw.sync();

    expect(url(page).value).toBe('https://example.invalid/typ');
  });

  test('every control has an accessible name', async () => {
    const page = await open();

    page.querySelectorAll('.Webhooks select, .Webhooks input').forEach((field) => expect(field.getAttribute('aria-label')).toBeTruthy());
  });

  test('shows the text of a delivery error without translating it', async () => {
    webhooks = [webhookData('1', { error: 'Unknown {webhook} <b>' })];
    const trans = jest.spyOn(app.translator, 'trans');
    const page = await open();

    expect(row(page).textContent).toContain('Unknown {webhook} <b>');
    expect(trans).not.toHaveBeenCalledWith('Unknown {webhook} <b>');
  });

  test('clicking the tags opens the tag modal once', async () => {
    const page = await open();
    const show = jest.spyOn(app.modal, 'show').mockResolvedValue();
    page.querySelector<HTMLElement>('.TagsLabel')!.click();

    expect(show).toHaveBeenCalledTimes(1);
  });

  test('another extension can add a control', async () => {
    extend(SettingsListItem.prototype, 'controlItems', (items) => {
      items.add('acme', <button className="acme-control" />, 15);
    });

    expect((await open()).querySelectorAll('.Webhook-input .acme-control')).toHaveLength(2);
  });
});

describe('deleting', () => {
  const remove = (page: Element) => page.querySelector<HTMLElement>('[data-webhook-id="1"] .Button--danger')!.click();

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

    expect(rows(page)).toEqual(left);
    expect(writes()).toHaveLength(confirmed ? 1 : 0);
  });
});

test('the debug setting is registered', async () => {
  const page = await open();

  expect(app.registry.getSettings('fof-webhooks')).toEqual([expect.objectContaining({ setting: 'fof-webhooks.debug', type: 'boolean' })]);
  expect(page.querySelector('.AdminPage-settingsForm .Checkbox--switch')).not.toBeNull();
});
