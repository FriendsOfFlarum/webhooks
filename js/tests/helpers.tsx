import { jest } from '@jest/globals';
import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import app from 'flarum/admin/app';
import type { SavedModelData } from 'flarum/common/Model';
import type { ApiPayloadPlural, ApiPayloadSingle } from 'flarum/common/Store';
import patchMithril from 'flarum/common/utils/patchMithril';
import RequestError, { type InternalFlarumRequestOptions } from 'flarum/common/utils/RequestError';
import TagListState from 'ext:flarum/tags/common/states/TagListState';
import Tag from 'ext:flarum/tags/common/models/Tag';

import extenders from '../src/admin/extend';
import type Webhook from '../src/admin/models/Webhook';

export const STARTED = 'Flarum\\Discussion\\Event\\Started';
export const POSTED = 'Flarum\\Post\\Event\\Posted';

type Reply = { status?: number; body?: unknown };
type Request = { method: string; url: string; body?: any };

let respond: (request: Request) => Reply | Promise<Reply>;

export const requests: Request[] = [];

export function onRequest(callback: typeof respond) {
  respond = callback;
}

export const writes = () => requests.filter(({ method }) => method !== 'GET');

export const webhookData = (id: string, attributes: Record<string, unknown> = {}): SavedModelData & { attributes: Record<string, unknown> } => ({
  type: 'fof-webhooks',
  id,
  attributes: {
    service: 'discord',
    url: `https://example.invalid/${id}`,
    error: null,
    events: [STARTED],
    groupId: 2,
    tagId: [],
    extraText: '',
    name: '',
    usePlainText: false,
    includeTags: false,
    maxPostContentLength: null,
    isValid: true,
    hasExpectedUrl: true,
    hasSecret: false,
    ...attributes,
  },
});

export const tagData = (id: string, name: string) => ({
  type: 'tags',
  id,
  attributes: { name, slug: name, color: '', icon: '', position: 0, isChild: false },
});

export const invalid = (attribute: string, detail: string): Reply => ({
  status: 422,
  body: { errors: [{ status: '422', detail, source: { pointer: `/data/attributes/${attribute}` } }] },
});

const group = (id: string, name: string): SavedModelData => ({ type: 'groups', id, attributes: { nameSingular: name, namePlural: `${name}s`, icon: null } });

export function bootstrap() {
  // The Jest preset leaves out the forum's `bidi` attribute.
  patchMithril(globalThis);

  bootstrapAdmin({
    extensions: {
      'fof-webhooks': {
        id: 'fof-webhooks',
        version: '1.0.0',
        description: '',
        icon: { name: 'fas fa-cog' },
        links: {},
        extra: { 'flarum-extension': { title: 'FoF Webhooks' } },
      },
    },
    settings: { extensions_enabled: '["fof-webhooks"]', 'fof-webhooks.debug': false },
    dbDriver: 'sqlite',
    'fof-webhooks.services': ['discord', 'slack', 'microsoft-teams', 'json'],
    'fof-webhooks.events': [STARTED, POSTED, 'Acme\\Shop\\Event\\Sold'],
  });

  app.bootExtensions({ 'fof-webhooks': { extend: extenders as any } });
  app.boot();
  app.store.models.tags = Tag;
  app.store.pushPayload({ data: [group('1', 'Admin'), group('2', 'Guest'), group('3', 'Member')] } as ApiPayloadPlural);
}

export function reset() {
  requests.length = 0;
  app.store['data'] = { ...app.store['data'], 'fof-webhooks': {}, tags: {} };
  app.tagList = new TagListState();
  app.alerts.clear();
  (flarum.extensions as any) = { 'flarum-tags': {} };

  jest.spyOn(m, 'request').mockImplementation((async (options: InternalFlarumRequestOptions<unknown>) => {
    const request = { method: options.method!, url: options.url, body: (options.body as { data?: unknown } | undefined)?.data };
    requests.push(request);

    const { status = 200, body = null } = await respond(request);
    if (status >= 400) throw new RequestError(status, JSON.stringify(body), options, {} as XMLHttpRequest);

    // As a copy: the store keeps what it is given.
    return JSON.parse(JSON.stringify(body));
  }) as any);
}

export const pushWebhook = (id = '1', attributes = {}) => app.store.pushPayload<Webhook>({ data: webhookData(id, attributes) } as ApiPayloadSingle);

export async function settle() {
  await new Promise((resolve) => setTimeout(resolve, 5));
  m.redraw.sync();
}

let root: HTMLElement;

export function mount(view: () => any): HTMLElement {
  root = document.createElement('div');
  document.body.appendChild(root);
  m.mount(root, { view });

  return root;
}

export function unmount() {
  m.mount(root, null);
  root.remove();
}

export function input(element: Element | null, value: string) {
  (element as HTMLInputElement).value = value;
  element!.dispatchEvent(new Event('input', { bubbles: true }));
}

export function change(element: Element | null, value: string) {
  input(element, value);
  element!.dispatchEvent(new Event('change', { bubbles: true }));
}
