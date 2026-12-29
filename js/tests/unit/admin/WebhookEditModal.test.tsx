import { jest } from '@jest/globals';
import app from 'flarum/admin/app';
import { extend } from 'flarum/common/extend';
import Stream from 'flarum/common/utils/Stream';

import WebhookEditModal from '../../../src/admin/components/WebhookEditModal';
import type Webhook from '../../../src/admin/models/Webhook';
import {
  bootstrap,
  input,
  invalid,
  mount,
  onRequest,
  POSTED,
  pushWebhook,
  reset,
  settle,
  STARTED,
  unmount,
  webhookData,
  writes,
} from '../../helpers';

beforeAll(bootstrap);

const animateHide = jest.fn();
const { fields, submitData } = WebhookEditModal.prototype;

beforeEach(() => {
  reset();
  animateHide.mockClear();
  onRequest(({ body }) => ({ body: { data: webhookData('1', { ...body.attributes }) } }));
});

afterEach(() => {
  unmount();
  jest.restoreAllMocks();
  Object.assign(WebhookEditModal.prototype, { fields, submitData });
});

const mountModal = (webhook: Webhook) =>
  mount(() => <WebhookEditModal webhook={webhook} state={app.modal} animateShow={() => {}} animateHide={animateHide} />);

const open = (attributes = {}): { modal: HTMLElement; webhook: Webhook } => {
  const webhook = pushWebhook('1', attributes);

  return { webhook, modal: mountModal(webhook) };
};

const field = (modal: Element, name: string) => modal.querySelector<HTMLInputElement>(`[name="${name}"]`)!;
const button = (modal: Element) => modal.querySelector<HTMLButtonElement>('button[type=submit]')!;
const event = (modal: Element, group: string) => modal.querySelector<HTMLInputElement>(`.Webhook-eventGroup[aria-label="${group}"] input`)!;
const submit = (modal: Element) => modal.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));

const type = (element: Element, value: string) => {
  input(element, value);
  m.redraw.sync();
};

describe('the dirty state', () => {
  test.each([
    ['a new webhook', {}],
    ['a webhook with empty values', { groupId: null, name: null, extraText: null, maxPostContentLength: null }],
  ])('nothing to save when %s is opened', (_, attributes) => {
    expect(button(open(attributes).modal).disabled).toBe(true);
  });

  test('a change can be saved, and undoing it leaves nothing to save', () => {
    const { modal } = open();

    type(field(modal, 'name'), 'Bot');
    expect(button(modal).disabled).toBe(false);

    type(field(modal, 'name'), '');
    expect(button(modal).disabled).toBe(true);
  });

  test('choosing the group it already has leaves nothing to save', () => {
    const { modal } = open({ groupId: 1 });
    const options = modal.querySelectorAll<HTMLButtonElement>('.Dropdown-menu button');

    options[1].click();
    m.redraw.sync();
    expect(button(modal).disabled).toBe(false);

    modal.querySelectorAll<HTMLButtonElement>('.Dropdown-menu button')[0].click();
    m.redraw.sync();
    expect(button(modal).disabled).toBe(true);
  });
});

describe('saving', () => {
  test('sends only what changed, once, and closes the modal', async () => {
    const { modal } = open();
    type(field(modal, 'maxPostContentLength'), '50');
    submit(modal);
    submit(modal);
    await settle();

    expect(writes().map(({ body }) => body.attributes)).toEqual([{ maxPostContentLength: 50 }]);
    expect(animateHide).toHaveBeenCalledTimes(1);
  });

  test('a change made while saving keeps the modal open', async () => {
    let answer!: () => void;
    onRequest(({ body }) => new Promise((resolve) => (answer = () => resolve({ body: { data: webhookData('1', body.attributes) } }))));
    const { modal } = open();
    type(field(modal, 'name'), 'Bot');
    submit(modal);
    await settle();
    type(field(modal, 'extraText'), 'Later');
    answer();
    await settle();

    expect(animateHide).not.toHaveBeenCalled();
    expect(field(modal, 'extraText').value).toBe('Later');

    submit(modal);
    await settle();
    expect(writes()[1].body.attributes).toEqual({ extraText: 'Later' });
  });

  test('an event that fails to save first keeps the modal open, with the reason', async () => {
    onRequest(({ body }) => (body.attributes.events ? { status: 500 } : { body: { data: webhookData('1', body.attributes) } }));
    const { modal, webhook } = open();
    event(modal, 'flarum.post').click();
    type(field(modal, 'name'), 'Bot');
    submit(modal);
    await settle();

    expect(webhook.name()).toBe('Bot');
    expect(animateHide).not.toHaveBeenCalled();
    expect(modal.querySelector('.Modal-alert')).not.toBeNull();
    expect(button(modal).disabled).toBe(true);
  });

  test('a refused value stays in its field, with the reason in the modal', async () => {
    onRequest(() => invalid('extraText', 'Too long.'));
    const { modal, webhook } = open();
    type(field(modal, 'extraText'), 'Long');
    submit(modal);
    await settle();

    expect(modal.querySelector('.Modal-alert')!.textContent).toContain('Too long.');
    expect(field(modal, 'extraText').value).toBe('Long');
    expect(document.activeElement).toBe(field(modal, 'extraText'));
    expect(webhook.extraText()).toBe('');
    expect(animateHide).not.toHaveBeenCalled();
    expect(button(modal).disabled).toBe(false);
  });

  test('a field another extension adds is saved', async () => {
    const secret = Stream('');
    extend(WebhookEditModal.prototype, 'fields', (items) => {
      items.add('secret', <input name="secret" bidi={secret} />, 35);
    });
    extend(WebhookEditModal.prototype, 'submitData', (data) => {
      data.secret = secret();
    });

    const { modal } = open();
    expect(button(modal).disabled).toBe(true);

    type(field(modal, 'secret'), 'abc');
    submit(modal);
    await settle();

    expect(writes()[0].body.attributes).toEqual({ secret: 'abc' });
  });
});

test('a webhook whose group no longer exists is shown as sent to guests, and can be saved', async () => {
  const { modal } = open({ groupId: 99 });

  expect(modal.querySelector('.Dropdown-toggle')!.textContent).toContain('Guests');
  expect(button(modal).disabled).toBe(true);

  type(field(modal, 'name'), 'Bot');
  submit(modal);
  await settle();

  expect(writes()[0].body.attributes).toEqual({ name: 'Bot' });
});

describe('events', () => {
  test('are grouped, including ones without a translation', () => {
    const { modal } = open();

    expect(Array.from(modal.querySelectorAll('.Webhook-eventGroup h3')).map((h3) => h3.textContent)).toEqual([
      'acme.shop',
      'flarum.discussion',
      'flarum.post',
    ]);
    expect(event(modal, 'flarum.discussion').checked).toBe(true);
    expect(event(modal, 'flarum.post').checked).toBe(false);
  });

  test('switching two on quickly keeps both, one request at a time', async () => {
    const answers: (() => void)[] = [];
    onRequest(({ body }) => new Promise((resolve) => answers.push(() => resolve({ body: { data: webhookData('1', body.attributes) } }))));

    const { modal, webhook } = open({ events: [] });
    event(modal, 'flarum.discussion').click();
    event(modal, 'flarum.post').click();
    await settle();

    expect(writes()).toHaveLength(1);

    answers[0]();
    await settle();
    expect(event(modal, 'flarum.post').checked).toBe(true);

    answers[1]();
    await settle();

    expect(webhook.events()).toEqual([STARTED, POSTED]);
    expect(event(modal, 'flarum.post').checked).toBe(true);
  });

  test('a failed change is switched back', async () => {
    onRequest(() => ({ status: 500 }));
    const { modal } = open({ events: [] });
    event(modal, 'flarum.post').click();
    await settle();

    expect(event(modal, 'flarum.post').checked).toBe(false);
    expect(modal.querySelector('.Modal-alert')).not.toBeNull();

    onRequest(({ body }) => ({ body: { data: webhookData('1', body.attributes) } }));
    event(modal, 'flarum.post').click();
    await settle();

    expect(event(modal, 'flarum.post').checked).toBe(true);
    expect(modal.querySelector('.Modal-alert')).toBeNull();
  });

  test('a failed change is not sent again with the next one', async () => {
    onRequest(({ body }) =>
      body.attributes.events.includes(STARTED) ? { status: 500 } : { body: { data: webhookData('1', body.attributes) } }
    );
    const { modal, webhook } = open({ events: [] });
    event(modal, 'flarum.discussion').click();
    event(modal, 'flarum.post').click();
    await settle();

    expect(webhook.events()).toEqual([POSTED]);
    expect(event(modal, 'flarum.discussion').checked).toBe(false);
    expect(event(modal, 'flarum.post').checked).toBe(true);
    expect(modal.querySelector('.Modal-alert')).not.toBeNull();
  });

  test('changes still being saved are there when the modal is opened again', async () => {
    const answers: (() => void)[] = [];
    onRequest(({ body }) => new Promise((resolve) => answers.push(() => resolve({ body: { data: webhookData('1', body.attributes) } }))));

    const { modal, webhook } = open({ events: [] });
    event(modal, 'flarum.discussion').click();
    event(modal, 'flarum.post').click();
    await settle();
    unmount();

    const reopened = mountModal(webhook);
    expect(event(reopened, 'flarum.post').checked).toBe(true);

    answers[0]();
    await settle();
    answers[1]();
    await settle();

    expect(webhook.events()).toEqual([STARTED, POSTED]);
    expect(event(reopened, 'flarum.post').checked).toBe(true);
  });
});

test('every field has a label', () => {
  const { modal } = open();

  modal.querySelectorAll<HTMLInputElement>('input').forEach((element) => expect(element.labels!.length).toBe(1));
  expect(modal.querySelector(`label[for="${modal.querySelector('.Dropdown-toggle')!.id}"]`)).not.toBeNull();
});
