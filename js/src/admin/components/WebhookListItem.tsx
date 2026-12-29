import type Mithril from 'mithril';

import app from 'flarum/admin/app';
import Component, { type ComponentAttrs } from 'flarum/common/Component';
import Alert from 'flarum/common/components/Alert';
import Button from 'flarum/common/components/Button';
import Icon from 'flarum/common/components/Icon';
import Tooltip from 'flarum/common/components/Tooltip';
import classList from 'flarum/common/utils/classList';
import extractText from 'flarum/common/utils/extractText';
import ItemList from 'flarum/common/utils/ItemList';
import type RequestError from 'flarum/common/utils/RequestError';

import tagsLabel from 'ext:flarum/tags/common/helpers/tagsLabel';

import type Webhook from '../models/Webhook';
import { serviceName, services } from '../utils/services';

const SERVICE_ICONS: Record<string, string> = {
  discord: 'fab fa-discord',
  slack: 'fab fa-slack',
  'microsoft-teams': 'fab fa-microsoft',
};

export interface WebhookListItemAttrs extends ComponentAttrs {
  webhook: Webhook;
  tagsLoaded: boolean;
}

export default class WebhookListItem extends Component<WebhookListItemAttrs> {
  deleting = false;

  view() {
    const { webhook } = this.attrs;

    return (
      <li className={classList('WebhookListItem', { 'WebhookListItem--paused': !webhook.events().length })} data-webhook-id={webhook.id()}>
        <span className="WebhookListItem-icon">
          <Icon name={this.icon()} />
        </span>
        <div className="WebhookListItem-main">
          <h4 className="WebhookListItem-name">{this.title()}</h4>
          <div className="WebhookListItem-url">
            <bdi dir="ltr">{this.shortUrl()}</bdi>
          </div>
          <ul className="WebhookListItem-info">{this.infoItems().toArray()}</ul>
        </div>
        <div className="WebhookListItem-actions">{this.actionItems().toArray()}</div>
        {this.alertItems().toArray()}
      </li>
    );
  }

  icon(): string {
    return SERVICE_ICONS[this.attrs.webhook.service()] ?? 'fas fa-link';
  }

  title(): string {
    const { webhook } = this.attrs;
    const service = serviceName(webhook.service());

    return webhook.name() ? `${webhook.name()} (${service})` : service;
  }

  /**
   * Tells it apart from others with the same title, for labels read or shown on their own.
   */
  fullTitle(): string {
    return `${this.title()}, ${this.shortUrl()}`;
  }

  /**
   * Enough to tell webhooks apart: whoever has the whole URL can post with it.
   */
  shortUrl(url: string = this.attrs.webhook.url()): string {
    try {
      const { host, pathname, search } = new URL(url);
      const path = pathname + search;

      if (path === '/') return host;

      return `${host}/…${path.slice(-Math.min(6, Math.ceil(path.length / 3)))}`;
    } catch {
      return url;
    }
  }

  infoItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    const { webhook } = this.attrs;

    items.add(
      'events',
      this.info('fas fa-bell', app.translator.trans('fof-webhooks.admin.webhooks.events_text', { count: webhook.events().length })),
      30
    );

    items.add(
      'audience',
      this.info('fas fa-eye', app.translator.trans(`fof-webhooks.admin.webhooks.audience_${webhook.isPublic() ? 'guests' : 'admins'}_text`)),
      20
    );

    if ('flarum-tags' in flarum.extensions) items.add('tags', this.info('fas fa-tags', this.tagsText()), 10);

    return items;
  }

  protected info(icon: string, content: Mithril.Children): Mithril.Children {
    return (
      <li>
        <Icon name={icon} />
        <span>{content}</span>
      </li>
    );
  }

  tagsText(): Mithril.Children {
    const { webhook, tagsLoaded } = this.attrs;
    const tags = webhook.tags();
    const count = webhook.tagId().length;

    if (!count) return app.translator.trans('fof-webhooks.admin.webhooks.any_tag_text');
    if (tags.length && (tagsLoaded || tags.length === count)) return tagsLabel(tags);

    return app.translator.trans('fof-webhooks.admin.webhooks.tags_text', { count });
  }

  actionItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    const name = this.fullTitle();
    const deleteLabel = app.translator.trans('fof-webhooks.admin.webhooks.delete_button');

    items.add(
      'edit',
      <Button
        className="Button"
        icon="fas fa-pencil-alt"
        disabled={this.deleting}
        // Until it is answered, the webhook holds values the server may yet refuse.
        loading={!this.deleting && this.attrs.webhook.pendingRequests > 0}
        aria-label={extractText(app.translator.trans('fof-webhooks.admin.webhooks.edit_a11y_label', { name }))}
        onclick={this.edit.bind(this)}
      >
        {app.translator.trans('fof-webhooks.admin.webhooks.edit_button')}
      </Button>,
      20
    );

    items.add(
      'delete',
      <Tooltip text={deleteLabel} ariaLabel={extractText(app.translator.trans('fof-webhooks.admin.webhooks.delete_a11y_label', { name }))}>
        <Button className="Button Button--icon Button--danger" icon="fas fa-trash" loading={this.deleting} onclick={this.delete.bind(this)} />
      </Tooltip>,
      10
    );

    return items;
  }

  alertItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    const { webhook, tagsLoaded } = this.attrs;
    const service = webhook.service();

    const add = (key: string, type: string, content: Mithril.Children, priority: number) =>
      items.add(
        key,
        <Alert className="WebhookListItem-alert" type={type} dismissible={false}>
          {content}
        </Alert>,
        priority
      );

    if (!webhook.events().length) {
      add('disabled', 'warning', app.translator.trans('fof-webhooks.admin.webhooks.no_events_text'), 30);
    }

    if (webhook.error()) {
      // Any URL: it can be the one from before an edit, or cut off with the end of the error.
      const error = webhook.error()!.replace(/https?:\/\/[^\s)]+/gi, (url) => this.shortUrl(url));

      add('deliveryError', 'error', app.translator.trans('fof-webhooks.admin.errors.delivery_failed', { error }), 20);
    }

    if (!services().includes(service)) {
      add('config', 'error', app.translator.trans('fof-webhooks.admin.errors.service_not_found', { service }), 10);
    } else if (!webhook.isValid()) {
      add('config', 'error', app.translator.trans('fof-webhooks.admin.errors.url_invalid', { service: serviceName(service) }), 10);
    } else if (!('flarum-tags' in flarum.extensions) && webhook.tagId().length) {
      add('config', 'error', app.translator.trans('fof-webhooks.admin.errors.tag_disabled'), 10);
    } else if (tagsLoaded && webhook.tags().length !== webhook.tagId().length) {
      add('config', 'error', app.translator.trans('fof-webhooks.admin.errors.tag_invalid'), 10);
    }

    return items;
  }

  edit() {
    app.modal.show(() => import('./WebhookEditModal'), { webhook: this.attrs.webhook });
  }

  async delete() {
    const { webhook } = this.attrs;

    const confirmed = await app.confirm({
      title: app.translator.trans('fof-webhooks.admin.webhooks.delete_confirm_title'),
      message: app.translator.trans('fof-webhooks.admin.webhooks.delete_confirm_text', { name: this.fullTitle() }),
      confirmText: app.translator.trans('fof-webhooks.admin.webhooks.delete_button'),
      danger: true,
    });

    if (!confirmed) return;

    this.deleting = true;
    m.redraw();

    try {
      await webhook.delete({}, { errorHandler: (error: RequestError) => (error.status === 404 ? undefined : false) });
    } catch (error) {
      // Already deleted elsewhere, so there's nothing left to manage here either.
      if ((error as RequestError).status === 404) {
        webhook.exists = false;
        app.store.remove(webhook);
      }
    }

    this.deleting = false;
    m.redraw();
  }
}
