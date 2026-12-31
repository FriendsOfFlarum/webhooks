import { jest } from '@jest/globals';
import app from 'flarum/admin/app';
import { extend } from 'flarum/common/extend';
import Stream from 'flarum/common/utils/Stream';

import WebhookEditModal from '../../../src/admin/components/WebhookEditModal';
import type Webhook from '../../../src/admin/models/Webhook';
import type { ITagSelectionModalAttrs } from 'ext:flarum/tags/common/components/TagSelectionModal';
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
  test('saves everything in the form in one request', async () => {
    const modal = mountModal();
    type(field(modal, 'url'), 'https://example.invalid/new');
    type(field(modal, 'name'), 'Bot');
    click(event(modal, 'flarum.post'));
    await submit(modal);

    expect(saved).toEqual({
      service: 'discord',
      url: 'https://example.invalid/new',
      events: [POSTED],
      groupId: 2,
      tagId: [],
      includeTags: false,
      name: 'Bot',
      extraText: '',
      usePlainText: false,
      maxPostContentLength: 0,
    });
    expect(writes()).toHaveLength(1);
    expect(oncreated).toHaveBeenCalledTimes(1);
    expect(animateHide).toHaveBeenCalledTimes(1);
  });

  test('submitting twice adds it once', async () => {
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

    onRequest(api);
    await submit(modal);

    expect(writes().map(({ method }) => method)).toEqual(['POST', 'POST']);
    expect(saved.url).toBe('https://example.invalid/new');
    expect(oncreated).toHaveBeenCalledTimes(1);
    expect(animateHide).toHaveBeenCalledTimes(1);
  });

  test('a change made meanwhile is saved to the webhook that was added', async () => {
    let answer!: () => void;
    onRequest((request) => new Promise((resolve) => (answer = () => resolve(api(request)))));
    const modal = mountModal();
    type(field(modal, 'url'), 'https://example.invalid/new');
    await submit(modal);
    type(field(modal, 'name'), 'Later');
    answer();
    await settle();

    expect(animateHide).not.toHaveBeenCalled();
    expect(modal.querySelector('h3')!.textContent).toContain('modal.edit_title');
    expect(button(modal).textContent).toContain('modal.save_button');

    onRequest(api);
    await submit(modal);

    expect(writes().map(({ body }) => body.id)).toEqual([undefined, '9']);
    expect(sent()[1]).toEqual({ name: 'Later' });
    expect(oncreated).toHaveBeenCalledTimes(1);
  });

  test('the form stays the one for adding while it closes', async () => {
    const modal = mountModal();
    type(field(modal, 'url'), 'https://example.invalid/new');
    await submit(modal);

    expect(animateHide).toHaveBeenCalledTimes(1);
    expect(modal.querySelector('h3')!.textContent).toContain('modal.add_title');
    expect(button(modal).textContent).toContain('modal.add_button');
  });

  test('sends what another extension shows preselected', async () => {
    extend(WebhookEditModal.prototype, 'submitData', (data) => {
      data.format = 'compact';
    });
    const modal = mountModal();
    type(field(modal, 'url'), 'https://example.invalid/new');
    await submit(modal);

    expect(sent()[0]).toMatchObject({ format: 'compact' });
  });

  test('needs a valid URL', () => {
    const modal = mountModal();

    expect(field(modal, 'url').validity.valueMissing).toBe(true);
    type(field(modal, 'url'), 'nope');
    expect(field(modal, 'url').validity.typeMismatch).toBe(true);
    type(field(modal, 'url'), 'https://example.invalid/new');
    expect(field(modal, 'url').validity.valid).toBe(true);
  });
});

describe('editing', () => {
  test.each([
    ['blank', ''],
    ['not a URL', 'nope'],
  ])('a stored URL that is %s does not stop the rest from being saved', (_, url) => {
    const { modal } = edit({ url });
    const form = modal.querySelector('form')!;

    type(field(modal, 'name'), 'Bot');
    expect(form.checkValidity()).toBe(true);

    type(field(modal, 'url'), 'still not a URL');
    expect(form.checkValidity()).toBe(false);

    type(field(modal, 'url'), url);
    expect(form.checkValidity()).toBe(true);
  });

  test('a URL cannot be removed', () => {
    const { modal } = edit();
    type(field(modal, 'url'), '');

    expect(modal.querySelector('form')!.checkValidity()).toBe(false);
  });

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

describe('events that are no longer available', () => {
  const GONE = 'Gone\\Extension\\Event\\Fired';

  test('are shown, and can be removed or kept', async () => {
    const { modal } = edit({ events: [STARTED, GONE] });

    expect(eventGroup(modal, 'unavailable').textContent).toContain(GONE);
    expect(event(modal, 'unavailable').checked).toBe(true);

    click(event(modal, 'unavailable'));
    expect(event(modal, 'unavailable').checked).toBe(false);
    click(event(modal, 'unavailable'));
    expect(button(modal).disabled).toBe(true);

    click(event(modal, 'unavailable'));
    await submit(modal);
    expect(sent()).toEqual([{ events: [STARTED] }]);
    expect(eventGroup(modal, 'unavailable')).toBeNull();
  });

  test('have their own name when there is a translation', () => {
    app.translator.addTranslations({ 'fof-webhooks.admin.settings.actions.acme.crm.won': 'Deal won' });

    expect(eventGroup(edit({ events: ['Acme\\Crm\\Event\\Won'] }).modal, 'unavailable').textContent).toContain('Deal won');
  });

  test('are not mentioned without any', () => {
    expect(eventGroup(edit().modal, 'unavailable')).toBeNull();
  });
});

describe('tags', () => {
  const picker = async (modal: Element) => {
    const show = jest.spyOn(app.modal, 'show').mockResolvedValue();
    choose(modal);
    await settle();
    expect(show).toHaveBeenLastCalledWith(expect.anything(), expect.anything(), true);

    return show.mock.calls[0][1] as unknown as Pick<ITagSelectionModalAttrs, 'selectedTags' | 'selectableTags' | 'onsubmit'>;
  };
  const chosen = (...ids: string[]) => ids.map((id) => app.store.getById<Tag>('tags', id)!);
  const tagsReply = (...tags: ReturnType<typeof tagData>[]) =>
    onRequest((request) => (request.method === 'GET' ? { body: { data: tags } } : api(request)));
  const choose = (modal: Element) => modal.querySelector<HTMLElement>('.WebhookEditModal-tags button')!.click();

  test('are chosen in a modal on top, starting from the current ones', async () => {
    const { modal } = edit({ tagId: ['5'] });
    const { selectedTags, onsubmit } = await picker(modal);
    expect(selectedTags!.map((tag) => tag.id())).toEqual(['5']);

    onsubmit!([]);
    await submit(modal);
    expect(sent()).toEqual([{ tagId: [] }]);
  });

  test('added since they were loaded are not lost', async () => {
    await app.tagList.load(['parent']);
    tagsReply(tagData('5', 'News'), tagData('6', 'Fresh'));
    const { modal } = edit({ tagId: ['6'] });
    const { selectedTags, onsubmit } = await picker(modal);

    expect(selectedTags!.map((tag) => tag.id())).toEqual(['6']);
    onsubmit!(selectedTags!);
    m.redraw.sync();
    expect(button(modal).disabled).toBe(true);
    expect(modal.querySelector('.TagsLabel')!.textContent).toBe('Fresh');
  });

  test('that were deleted stay until they are removed', async () => {
    const { modal } = edit({ tagId: ['404'] });
    const notice = () => modal.querySelector('.WebhookEditModal-deletedTags');
    expect(notice()).toBeNull();

    const { selectedTags, onsubmit } = await picker(modal);
    expect(selectedTags).toEqual([]);
    onsubmit!([]);
    m.redraw.sync();
    expect(button(modal).disabled).toBe(true);
    expect(notice()).not.toBeNull();

    onsubmit!(chosen('5'));
    m.redraw.sync();
    expect(modal.querySelector('.TagsLabel')!.textContent).toBe('News');

    click(notice()!.querySelector('button')!);
    expect(notice()).toBeNull();
    expect(document.activeElement).toBe(modal.querySelector('.WebhookEditModal-tags button'));
    await submit(modal);
    expect(sent()).toEqual([{ tagId: ['5'] }]);
  });

  test('that turn up while the picker is open are not lost', async () => {
    const { modal } = edit({ tagId: ['405'] });
    const { onsubmit } = await picker(modal);
    app.store.pushPayload<Tag>({ data: tagData('405', 'Late') });
    onsubmit!([]);
    m.redraw.sync();

    expect(button(modal).disabled).toBe(true);
  });

  test('that were deleted since they were loaded are not offered', async () => {
    app.store.pushPayload<Tag[]>({ data: [tagData('406', 'Old'), tagData('408', 'Unused')] });
    const { modal } = edit({ tagId: ['406', '407'] });
    const { selectedTags, selectableTags } = await picker(modal);

    expect(selectedTags).toEqual([]);
    expect(selectableTags!(app.store.all<Tag>('tags')).map((tag) => tag.id())).toEqual(['5']);
    // Other pages use the store too.
    expect(app.store.getById('tags', '406')).toBeTruthy();
  });

  test('chosen again in another order are not a change', async () => {
    tagsReply(tagData('5', 'News'), tagData('6', 'Help'));
    const { modal } = edit({ tagId: ['6', '5'] });
    const { onsubmit } = await picker(modal);
    onsubmit!(chosen('5', '6'));
    m.redraw.sync();

    expect(button(modal).disabled).toBe(true);
  });

  test('are counted while some are not loaded', () => {
    app.store.pushPayload<Tag>({ data: tagData('5', 'News') });
    const { modal } = edit({ tagId: ['5', '66'] });

    expect(modal.querySelector('.WebhookEditModal-tags')!.textContent).toContain('webhooks.tags_text');
    expect(modal.querySelector('.TagsLabel')).toBeNull();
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
    // As core's `ModalManager` draws it, for a modal that isn't open any more.
    modal.className = 'ModalManager';
    modal.dataset.modalKey = '1';
    choose(modal);
    await settle();

    expect(show).not.toHaveBeenCalled();
  });

  test('can be shown in the messages of each service', () => {
    const { modal } = edit({ tagId: ['5'] });

    ['discord', 'slack', 'microsoft-teams'].forEach((service) => {
      change(field(modal, 'service'), service);
      m.redraw.sync();
      expect(modal.textContent).toContain('modal.include_tags_label');
    });
  });

  test('are not offered without the Tags extension', () => {
    expect(edit({ tagId: ['5'] }).modal.textContent).toContain('modal.include_tags_label');
    unmount();
    (flarum.extensions as any) = {};
    const { modal } = edit({ tagId: [] });

    expect(modal.querySelector('.WebhookEditModal-tags')).toBeNull();
    expect(modal.textContent).not.toContain('modal.include_tags_label');
  });

  test('can only be removed without the Tags extension', async () => {
    flarum.extensions = {};
    const { modal } = edit({ tagId: ['5'] });
    const toggle = () => modal.querySelector<HTMLButtonElement>('.WebhookEditModal-tags button')!;

    expect(modal.textContent).toContain('modal.tags_disabled_help');
    expect(modal.querySelector('.WebhookEditModal-tags')!.textContent).toContain('webhooks.tags_text');

    click(toggle());
    expect(modal.querySelector('.WebhookEditModal-tags')!.textContent).toContain('webhooks.any_tag_text');
    click(toggle());
    expect(button(modal).disabled).toBe(true);
    click(toggle());
    await submit(modal);

    expect(sent()).toEqual([{ tagId: [] }]);
  });
});

test('every field has a label', () => {
  edit({ tagId: ['5'] })
    .modal.querySelectorAll<HTMLInputElement>('input, select')
    .forEach((element) => expect(element.labels!.length).toBe(1));
});

describe('the secret', () => {
  const SECRET = 'it-is-a-secret-to-everybody';
  const buttons = (modal: Element) => Array.from(modal.querySelectorAll<HTMLButtonElement>('.WebhookEditModal-secretActions button'));
  const notice = (modal: Element) => modal.querySelector('.WebhookEditModal-secretNotice')!.textContent;

  beforeEach(() => {
    onRequest(({ method, body, ...request }) => {
      const { secret, ...attributes } = body?.attributes ?? {};
      const response = api({ method, body: { ...body, attributes }, ...request });

      if (secret !== undefined) response.body.data.attributes.hasSecret = secret !== null;

      return response;
    });
  });

  test('is only for services that get data', () => {
    const { modal } = edit({ service: 'slack', hasSecret: true });
    expect(field(modal, 'secret')).toBeNull();
    expect(field(modal, 'extraText')).not.toBeNull();

    change(field(modal, 'service'), 'json');
    m.redraw.sync();
    expect(field(modal, 'secret')).not.toBeNull();
    expect(field(modal, 'extraText')).toBeNull();

    type(field(modal, 'secret'), SECRET);
    change(field(modal, 'service'), 'slack');
    m.redraw.sync();
    expect(button(modal).disabled).toBe(true);
  });

  test('can be generated when adding, ready to be copied', async () => {
    const modal = mountModal();
    change(field(modal, 'service'), 'json');
    m.redraw.sync();
    type(field(modal, 'url'), 'https://example.invalid/new');
    expect(notice(modal)).toBe('');

    click(buttons(modal)[0]);
    const { value, selectionStart, selectionEnd } = field(modal, 'secret');
    expect(value).toMatch(/^[0-9a-f]{64}$/);
    expect([selectionStart, selectionEnd]).toEqual([0, 64]);
    expect(notice(modal)).not.toBe('');

    click(buttons(modal)[0]);
    expect(field(modal, 'secret').value).not.toBe(value);

    await submit(modal);
    expect(sent()[0].secret).toMatch(/^[0-9a-f]{64}$/);
    expect(animateHide).toHaveBeenCalledTimes(1);
    expect(field(modal, 'secret').value).toBe('');
  });

  test('is left out when adding without one', async () => {
    const modal = mountModal();
    change(field(modal, 'service'), 'json');
    m.redraw.sync();
    type(field(modal, 'url'), 'https://example.invalid/new');
    expect(buttons(modal)).toHaveLength(1);
    await submit(modal);

    expect(sent()[0]).not.toHaveProperty('secret');
  });

  test('that is stored is kept unless it is replaced', async () => {
    const { modal } = edit({ service: 'json', hasSecret: true });
    expect(field(modal, 'secret').value).toBe('');
    expect(field(modal, 'secret').placeholder).not.toBe('');
    expect(button(modal).disabled).toBe(true);

    type(field(modal, 'name'), 'Bot');
    await submit(modal);

    expect(sent()).toEqual([{ name: 'Bot' }]);
  });

  test('that is stored can be replaced', async () => {
    const { modal, webhook } = edit({ service: 'json', hasSecret: true });
    type(field(modal, 'secret'), ` ${SECRET} `);
    expect(buttons(modal)).toHaveLength(1);
    await submit(modal);

    expect(sent()).toEqual([{ secret: SECRET }]);
    expect(webhook.hasSecret()).toBe(true);
  });

  test('that is stored can be removed, once that is saved', async () => {
    const { modal, webhook } = edit({ service: 'json', hasSecret: true });

    click(buttons(modal)[1]);
    expect(notice(modal)).not.toBe('');
    expect(field(modal, 'secret').placeholder).toBe('');
    expect(button(modal).disabled).toBe(false);
    click(buttons(modal)[1]);
    expect(notice(modal)).toBe('');
    expect(button(modal).disabled).toBe(true);

    click(buttons(modal)[1]);
    await submit(modal);

    expect(sent()).toEqual([{ secret: null }]);
    expect(webhook.hasSecret()).toBe(false);
    expect(buttons(modal)).toHaveLength(1);
  });

  test('that is only spaces does not count as one', async () => {
    const { modal } = edit({ service: 'json', hasSecret: true });

    click(buttons(modal)[1]);
    const removing = notice(modal);
    type(field(modal, 'secret'), ' '.repeat(16));

    expect(notice(modal)).toBe(removing);
    expect(buttons(modal)).toHaveLength(2);
  });

  test('is cleared once it is saved, also if the service changed meanwhile', async () => {
    const { modal } = edit({ service: 'json' });
    type(field(modal, 'secret'), SECRET);
    const submitted = submit(modal);
    change(field(modal, 'service'), 'slack');
    await submitted;

    change(field(modal, 'service'), 'json');
    m.redraw.sync();
    expect(field(modal, 'secret').value).toBe('');
  });

  test('that is refused stays in the form', async () => {
    onRequest(() => invalid('secret', 'Too short.'));
    const { modal } = edit({ service: 'json' });
    type(field(modal, 'secret'), SECRET);
    await submit(modal);

    expect(field(modal, 'secret').value).toBe(SECRET);
    expect(document.activeElement).toBe(field(modal, 'secret'));
  });

  test('is not needed to offer the tags', () => {
    const { modal } = edit({ service: 'json', tagId: [] });

    expect(modal.querySelector('.WebhookEditModal-message')!.textContent).toContain('include_tags_data_label');
  });
});
