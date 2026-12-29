import { jest } from '@jest/globals';
import app from 'flarum/admin/app';
import FormModal from 'flarum/common/components/FormModal';
import { extend } from 'flarum/common/extend';
import Stream from 'flarum/common/utils/Stream';

import WebhookEditModal from '../../../src/admin/components/WebhookEditModal';
import type Webhook from '../../../src/admin/models/Webhook';
import type Tag from 'ext:flarum/tags/common/models/Tag';
import {
  bootstrap,
  change,
  input,
  invalid,
  mount,
  onRequest,
  POSTED,
  pushWebhook,
  reset,
  settle,
  STARTED,
  tagData,
  unmount,
  webhookData,
  writes,
} from '../../helpers';

beforeAll(bootstrap);

const animateHide = jest.fn();
const oncreated = jest.fn();
const { messageFields, submitData } = WebhookEditModal.prototype;

let saved: Record<string, unknown>;

const api = ({ method, url, body }: any): any => {
  if (method === 'GET') return { body: { data: url.endsWith('/tags') ? [tagData('5', 'News')] : [] } };

  Object.assign(saved, body.attributes);
  // As the API does: a new webhook has no events, whatever was sent.
  if (!body.id) saved.events = [];

  return { body: { data: webhookData(body.id ?? '9', saved) } };
};

beforeEach(() => {
  reset();
  animateHide.mockClear();
  oncreated.mockClear();
  saved = {};
  onRequest(api);
});

afterEach(() => {
  unmount();
  jest.restoreAllMocks();
  Object.assign(WebhookEditModal.prototype, { messageFields, submitData });
});

const mountModal = (webhook?: Webhook) =>
  mount(() => <WebhookEditModal webhook={webhook} oncreated={oncreated} state={app.modal} animateShow={() => {}} animateHide={animateHide} />);

const edit = (attributes = {}): { modal: HTMLElement; webhook: Webhook } => {
  const webhook = pushWebhook('1', (saved = attributes));

  return { webhook, modal: mountModal(webhook) };
};

const field = (modal: Element, name: string) => modal.querySelector<HTMLInputElement>(`[name="${name}"]`)!;
const button = (modal: Element) => modal.querySelector<HTMLButtonElement>('button[type=submit]')!;
const eventGroup = (modal: Element, group: string) => modal.querySelector(`.WebhookEditModal-eventGroup[aria-label="${group}"]`)!;
const event = (modal: Element, group: string) => eventGroup(modal, group).querySelector<HTMLInputElement>('input')!;
const sent = () => writes().map(({ body }) => body.attributes);

const type = (element: Element, value: string) => {
  input(element, value);
  m.redraw.sync();
};
const click = (element: HTMLElement) => {
  element.click();
  m.redraw.sync();
};
const submit = async (modal: Element) => {
  modal.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await settle();
};

describe('adding', () => {
  test('saves everything in the form, including events', async () => {
    const modal = mountModal();
    type(field(modal, 'url'), 'https://example.invalid/new');
    type(field(modal, 'name'), 'Bot');
    click(event(modal, 'flarum.post'));
    await submit(modal);

    expect(saved).toEqual({ service: 'discord', url: 'https://example.invalid/new', name: 'Bot', events: [POSTED] });
    expect(oncreated).toHaveBeenCalledTimes(1);
    expect(animateHide).toHaveBeenCalledTimes(1);
  });

  test('without events takes one request', async () => {
    const modal = mountModal();
    type(field(modal, 'url'), 'https://example.invalid/new');
    await submit(modal);

    expect(sent()).toEqual([{ service: 'discord', url: 'https://example.invalid/new' }]);
  });

  test('submitting twice adds it once, also where core does not see to that', async () => {
    jest.spyOn(FormModal.prototype as any, 'submitOnce').mockImplementation(function (this: any, e: any) {
      return this.onsubmit(e);
    });
    const modal = mountModal();
    type(field(modal, 'url'), 'https://example.invalid/new');
    submit(modal);
    await submit(modal);

    expect(writes()).toHaveLength(1);
  });

  test('a refused URL keeps what was entered, with the reason', async () => {
    onRequest(() => invalid('url', 'Not a webhook URL.'));
    const modal = mountModal();
    type(field(modal, 'url'), 'https://example.invalid/new');
    await submit(modal);

    expect(modal.querySelector('.Modal-alert')!.textContent).toContain('Not a webhook URL.');
    expect(field(modal, 'url').value).toBe('https://example.invalid/new');
    expect(document.activeElement).toBe(field(modal, 'url'));
    expect(oncreated).not.toHaveBeenCalled();
    expect(animateHide).not.toHaveBeenCalled();
  });

  test('when only its events fail to save, trying again does not add it twice', async () => {
    onRequest((request) => (request.body.attributes.events ? { status: 500 } : api(request)));
    const modal = mountModal();
    type(field(modal, 'url'), 'https://example.invalid/new');
    click(event(modal, 'flarum.post'));
    await submit(modal);

    expect(modal.querySelector('.Modal-alert')).not.toBeNull();
    expect(event(modal, 'flarum.post').checked).toBe(true);
    expect(oncreated).toHaveBeenCalledTimes(1);

    onRequest(api);
    await submit(modal);

    expect(writes().filter(({ body }) => !body.id)).toHaveLength(1);
    expect(saved.events).toEqual([POSTED]);
    expect(oncreated).toHaveBeenCalledTimes(1);
    expect(animateHide).toHaveBeenCalledTimes(1);
  });
});

describe('editing', () => {
  test.each([
    ['a webhook', {}],
    ['a webhook with empty values', { groupId: null, tagId: null, name: null, extraText: null, maxPostContentLength: null }],
    ['a webhook whose group no longer exists', { groupId: 99 }],
    ['a webhook whose service no longer exists', { service: 'acme' }],
  ])('%s starts with nothing to save', (_, attributes) => {
    expect(button(edit(attributes).modal).disabled).toBe(true);
  });

  test('a service that no longer exists can be chosen again', () => {
    const { modal } = edit({ service: 'acme' });
    change(field(modal, 'service'), 'slack');
    m.redraw.sync();
    change(field(modal, 'service'), 'acme');
    m.redraw.sync();

    expect(button(modal).disabled).toBe(true);
  });

  test('undoing a change leaves nothing to save', () => {
    const { modal } = edit({ events: [STARTED, POSTED] });

    type(field(modal, 'name'), 'Bot');
    expect(button(modal).disabled).toBe(false);
    type(field(modal, 'name'), '');
    expect(button(modal).disabled).toBe(true);

    click(event(modal, 'flarum.discussion'));
    expect(button(modal).disabled).toBe(false);
    click(event(modal, 'flarum.discussion'));
    expect(button(modal).disabled).toBe(true);
  });

  test('sends only what changed, once, and closes', async () => {
    const { modal } = edit();
    type(field(modal, 'maxPostContentLength'), '50');
    submit(modal);
    await submit(modal);

    expect(sent()).toEqual([{ maxPostContentLength: 50 }]);
    expect(animateHide).toHaveBeenCalledTimes(1);
  });

  test('saves nothing until submitted', async () => {
    const { modal } = edit();
    click(event(modal, 'flarum.post'));
    change(field(modal, 'service'), 'slack');
    await settle();

    expect(writes()).toEqual([]);
  });

  test('one sent to a group that sees more than guests can be made public', async () => {
    const { modal } = edit({ groupId: 3 });
    expect(field(modal, 'groupId').value).toBe('admins');
    change(field(modal, 'groupId'), 'guests');
    m.redraw.sync();
    await submit(modal);

    expect(sent()).toEqual([{ groupId: 2 }]);
  });

  test('a failed save keeps the form open, and the error goes once it succeeds', async () => {
    onRequest(() => ({ status: 500 }));
    const { modal } = edit();
    type(field(modal, 'name'), 'Bot');
    await submit(modal);

    expect(modal.querySelector('.Modal-alert')).not.toBeNull();
    expect(button(modal).disabled).toBe(false);
    expect(animateHide).not.toHaveBeenCalled();

    onRequest(api);
    await submit(modal);

    expect(modal.querySelector('.Modal-alert')).toBeNull();
    expect(animateHide).toHaveBeenCalledTimes(1);
  });

  test('a change made while saving keeps the form open', async () => {
    let answer!: () => void;
    onRequest((request) => new Promise((resolve) => (answer = () => resolve(api(request)))));
    const { modal } = edit();
    type(field(modal, 'name'), 'Bot');
    await submit(modal);
    type(field(modal, 'extraText'), 'Later');
    answer();
    await settle();

    expect(animateHide).not.toHaveBeenCalled();
    await submit(modal);
    expect(sent()[1]).toEqual({ extraText: 'Later' });
  });

  test('a field another extension adds is saved', async () => {
    const secret = Stream('');
    extend(WebhookEditModal.prototype, 'messageFields', (items) => {
      items.add('secret', <input name="secret" bidi={secret} />);
    });
    extend(WebhookEditModal.prototype, 'submitData', (data) => {
      data.secret = secret();
    });

    const { modal } = edit();
    expect(button(modal).disabled).toBe(true);
    type(field(modal, 'secret'), 'abc');
    await submit(modal);

    expect(sent()).toEqual([{ secret: 'abc' }]);
  });
});

describe('events', () => {
  test('are grouped, including ones without a translation', () => {
    const { modal } = edit();

    expect(Array.from(modal.querySelectorAll('.WebhookEditModal-eventGroup h4')).map((h4) => h4.textContent)).toEqual([
      'flarum.discussion',
      'flarum.post',
      'acme.shop',
    ]);
    expect(event(modal, 'flarum.discussion').checked).toBe(true);
    expect(event(modal, 'flarum.post').checked).toBe(false);
  });

  test('a whole group can be switched at once', () => {
    const HIDDEN = 'Flarum\\Post\\Event\\Hidden';
    const events = app.data['fof-webhooks.events'] as string[];
    jest.replaceProperty(app.data as any, 'fof-webhooks.events', [...events, HIDDEN]);
    const { modal } = edit({ events: [STARTED, HIDDEN] });
    const checked = () => Array.from(eventGroup(modal, 'flarum.post').querySelectorAll('input')).map((input) => input.checked);
    const toggle = () => eventGroup(modal, 'flarum.post').querySelector<HTMLElement>('button')!;

    expect(checked()).toEqual([false, true]);
    click(toggle());
    expect(checked()).toEqual([true, true]);
    expect(event(modal, 'flarum.discussion').checked).toBe(true);

    click(toggle());
    expect(checked()).toEqual([false, false]);
    expect(event(modal, 'flarum.discussion').checked).toBe(true);
  });
});

describe('tags', () => {
  const choose = (modal: Element) => modal.querySelector<HTMLElement>('.WebhookEditModal-tags button')!.click();

  test('are chosen in a modal on top, starting from the current ones', async () => {
    const show = jest.spyOn(app.modal, 'show').mockResolvedValue();
    const { modal } = edit({ tagId: ['5'] });
    choose(modal);
    await settle();

    const [, attrs, stacked] = show.mock.calls[0] as unknown as [unknown, { selectedTags: Tag[]; onsubmit: (tags: Tag[]) => void }, boolean];
    expect(stacked).toBe(true);
    expect(attrs.selectedTags.map((tag) => tag.id())).toEqual(['5']);

    attrs.onsubmit([]);
    await submit(modal);
    expect(sent()).toEqual([{ tagId: [] }]);
  });

  test('cannot be replaced when they fail to load', async () => {
    onRequest(() => ({ status: 500 }));
    const show = jest.spyOn(app.modal, 'show').mockResolvedValue();
    const { modal } = edit({ tagId: ['5'] });
    choose(modal);
    await settle();

    expect(show).not.toHaveBeenCalled();
    expect(button(modal).disabled).toBe(true);
  });

  test('are not offered once the form is closed', async () => {
    const show = jest.spyOn(app.modal, 'show').mockResolvedValue();
    const { modal } = edit();
    choose(modal);
    unmount();
    await settle();

    expect(show).not.toHaveBeenCalled();
  });

  test('are not offered without the Tags extension', () => {
    expect(edit({ tagId: ['5'] }).modal.textContent).toContain('modal.include_tags_label');
    unmount();
    (flarum.extensions as any) = {};
    const { modal } = edit({ tagId: ['5'] });

    expect(modal.querySelector('.WebhookEditModal-tags')).toBeNull();
    expect(modal.textContent).not.toContain('modal.include_tags_label');
  });
});

test('every field has a label', () => {
  edit({ tagId: ['5'] })
    .modal.querySelectorAll<HTMLInputElement>('input, select')
    .forEach((element) => expect(element.labels!.length).toBe(1));
});
