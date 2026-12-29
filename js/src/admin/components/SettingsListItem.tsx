import type Mithril from 'mithril';

import app from 'flarum/admin/app';
import Component, { type ComponentAttrs } from 'flarum/common/Component';
import Alert, { type AlertAttrs } from 'flarum/common/components/Alert';
import Button from 'flarum/common/components/Button';
import Select from 'flarum/common/components/Select';
import Tooltip from 'flarum/common/components/Tooltip';
import extractText from 'flarum/common/utils/extractText';
import generateElementId from 'flarum/common/utils/generateElementId';
import ItemList from 'flarum/common/utils/ItemList';
import type RequestError from 'flarum/common/utils/RequestError';
import Stream from 'flarum/common/utils/Stream';
import withAttr from 'flarum/common/utils/withAttr';

import tagsLabel from 'ext:flarum/tags/common/helpers/tagsLabel';
import type Tag from 'ext:flarum/tags/common/models/Tag';

import type Webhook from '../models/Webhook';

export type TagsStatus = 'disabled' | 'loading' | 'loaded' | 'failed';

export interface FailedSave {
  value: unknown;
  alert: AlertAttrs | null;
}

export interface SettingsListItemAttrs extends ComponentAttrs {
  webhook: Webhook;
  services: Record<string, string>;
  tagsStatus: TagsStatus;
}

export default class SettingsListItem extends Component<SettingsListItemAttrs> {
  url!: Stream<string>;

  pending: Record<string, { value: unknown }> = {};

  /** Kept here, as core's alert goes away once the next request starts. */
  failedSaves: Record<string, FailedSave> = {};

  deleting = false;
  protected removed = false;

  protected readonly saveErrorId = generateElementId();

  oninit(vnode: Mithril.Vnode<SettingsListItemAttrs, this>) {
    super.oninit(vnode);

    this.url = Stream(this.attrs.webhook.url());
  }

  onremove(vnode: Mithril.VnodeDOM<SettingsListItemAttrs, this>) {
    super.onremove(vnode);

    this.removed = true;
  }

  view() {
    return (
      <div className="Webhooks--row" data-webhook-id={this.attrs.webhook.id()}>
        <div className="Webhook-input">{this.controlItems().toArray()}</div>
        {this.alertItems().toArray()}
      </div>
    );
  }

  controlItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    const { webhook, services, tagsStatus } = this.attrs;

    items.add(
      'service',
      <Select
        options={services}
        value={this.pending.service?.value ?? webhook.service()}
        onchange={(service: string) => this.save('service', service)}
        aria-label={extractText(app.translator.trans('fof-webhooks.admin.settings.item.service_label'))}
        disabled={this.deleting}
      />,
      50
    );

    items.add(
      'url',
      <input
        className="FormControl Webhook-url"
        type="url"
        value={this.url()}
        oninput={withAttr('value', this.url)}
        onchange={this.saveUrl.bind(this)}
        // Not `disabled`, which would take the focus away from the field.
        readonly={!!this.pending.url}
        disabled={this.deleting}
        placeholder={extractText(app.translator.trans('fof-webhooks.admin.settings.help.url'))}
        aria-label={extractText(app.translator.trans('fof-webhooks.admin.settings.item.url_label'))}
        aria-invalid={this.failedSaves.url ? 'true' : undefined}
        aria-describedby={this.failedSaves.url ? this.failedSaveId('url') : undefined}
      />,
      40
    );

    if (tagsStatus !== 'disabled') {
      items.add('tags', this.tagsButton(), 30);
    }

    items.add(
      'edit',
      <Tooltip text={app.translator.trans('fof-webhooks.admin.settings.item.edit_tooltip')}>
        <Button className="Button Button--icon Webhook-button" icon="fas fa-edit" disabled={this.deleting} onclick={this.edit.bind(this)} />
      </Tooltip>,
      20
    );

    items.add(
      'delete',
      <Tooltip text={app.translator.trans('fof-webhooks.admin.settings.item.delete_tooltip')}>
        <Button
          className="Button Button--danger Button--icon Webhook-button"
          icon="fas fa-times"
          loading={this.deleting}
          onclick={this.delete.bind(this)}
        />
      </Tooltip>,
      10
    );

    return items;
  }

  tagsButton(): Mithril.Children {
    const action = extractText(app.translator.trans('fof-webhooks.admin.settings.item.edit_tags_button'));
    const tags = this.knownTags();
    const label = this.tagsButtonLabel();
    const selection = tags.length ? tags.map((tag) => tag.name()).join(', ') : extractText(label);

    return (
      <Tooltip text={action} ariaLabel={selection === action ? action : `${selection}, ${action}`}>
        <Button
          className="Button Webhook-tags"
          loading={!!this.pending.tagId}
          disabled={this.attrs.tagsStatus !== 'loaded' || this.deleting}
          onclick={this.editTags.bind(this)}
        >
          {label}
        </Button>
      </Tooltip>
    );
  }

  tagsButtonLabel(): Mithril.Children {
    const tags = this.knownTags();

    if (tags.length) return tagsLabel(tags);

    // The webhook has tags, but they aren't loaded or no longer exist.
    if (this.attrs.webhook.tagId().length) return app.translator.trans('fof-webhooks.admin.settings.item.edit_tags_button');

    return app.translator.trans('fof-webhooks.admin.settings.item.tag_any_label');
  }

  alertItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    const { webhook, services, tagsStatus } = this.attrs;
    const service = webhook.service();

    const add = (key: string, content: Mithril.Children, priority: number, attrs: Mithril.Attributes = {}) =>
      items.add(
        key,
        <Alert className="Webhook-error" type="error" dismissible={false} {...attrs}>
          {content}
        </Alert>,
        priority
      );

    Object.keys(this.failedSaves).forEach((attribute) => items.add(`failedSave-${attribute}`, this.failedSaveAlert(attribute), 40));

    if (!webhook.events().length) {
      add('disabled', app.translator.trans('fof-webhooks.admin.settings.help.disabled'), 30, { type: undefined });
    }

    // Text to show as it is, not a translation key.
    if (webhook.error()) {
      add('deliveryError', webhook.error(), 20);
    }

    if (!services[service]) {
      add('config', app.translator.trans('fof-webhooks.admin.errors.service_not_found', { service }), 10);
    } else if (!webhook.isValid()) {
      add('config', app.translator.trans('fof-webhooks.admin.errors.url_invalid'), 10);
    } else if (tagsStatus === 'disabled' && webhook.tagId().length) {
      add('config', app.translator.trans('fof-webhooks.admin.errors.tag_disabled'), 10);
    } else if (tagsStatus === 'loaded' && this.knownTags().length !== webhook.tagId().length) {
      add('config', app.translator.trans('fof-webhooks.admin.errors.tag_invalid'), 10);
    }

    return items;
  }

  failedSaveAlert(attribute: string): Mithril.Children {
    const { alert } = this.failedSaves[attribute];

    return (
      <Alert
        {...alert}
        id={this.failedSaveId(attribute)}
        className="Webhook-error Webhook-saveError"
        role="alert"
        title={this.attributeLabel(attribute)}
        controls={[
          <Button className="Button Button--link Webhook-retry" disabled={this.deleting} onclick={this.retry.bind(this, attribute)}>
            {app.translator.trans('fof-webhooks.admin.settings.retry_button')}
          </Button>,
          ...((alert?.controls || []) as Mithril.Vnode[]),
        ]}
        ondismiss={this.dismiss.bind(this, attribute)}
      />
    );
  }

  protected attributeLabel(attribute: string): Mithril.Children {
    const labels: Record<string, string> = { service: 'service_label', url: 'url_label', tagId: 'tags_label' };

    return attribute in labels ? app.translator.trans(`fof-webhooks.admin.settings.item.${labels[attribute]}`) : null;
  }

  protected failedSaveId(attribute: string): string {
    return `${this.saveErrorId}-${attribute}`;
  }

  protected knownTags(): Tag[] {
    return this.attrs.webhook.tags().filter((tag): tag is Tag => !!tag);
  }

  edit() {
    app.modal.show(() => import('./WebhookEditModal'), { webhook: this.attrs.webhook });
  }

  editTags() {
    app.modal.show(() => import('ext:flarum/tags/common/components/TagSelectionModal'), {
      selectedTags: this.knownTags(),
      onsubmit: (tags: Tag[]) =>
        this.save(
          'tagId',
          tags.map((tag) => tag.id()!)
        ),
    });
  }

  async saveUrl() {
    await this.save('url', this.url());

    if (!this.failedSaves.url) this.url(this.attrs.webhook.url());
  }

  retry(attribute: string) {
    const failed = this.failedSaves[attribute];

    // Leaving the URL field for the button may have saved a newer value already.
    if (failed) this.save(attribute, failed.value);
  }

  dismiss(attribute: string) {
    delete this.failedSaves[attribute];

    if (attribute === 'url') this.url(this.attrs.webhook.url());
  }

  async save(attribute: string, value: unknown) {
    const pending = { value };

    this.pending[attribute] = pending;
    delete this.failedSaves[attribute];

    try {
      await this.attrs.webhook.save({ [attribute]: value }, { errorHandler: this.onSaveError.bind(this, attribute, pending) });
    } catch {
      // Shown by `onSaveError()`.
    }

    if (this.pending[attribute] === pending) delete this.pending[attribute];

    m.redraw();
  }

  protected onSaveError(attribute: string, pending: { value: unknown }, error: RequestError): void | false {
    // Leaves it to core's alert once this row is gone.
    if (this.removed) return false;

    // A newer value is waiting for its turn.
    if (this.pending[attribute] !== pending) return;

    this.failedSaves[attribute] = { value: pending.value, alert: error.alert };
  }

  async delete() {
    const { webhook, services } = this.attrs;

    const confirmed = await app.confirm({
      message: app.translator.trans('fof-webhooks.admin.settings.item.delete_confirm_alert', {
        service: services[webhook.service()] ?? webhook.service(),
      }),
      confirmText: app.translator.trans('fof-webhooks.admin.settings.item.delete_tooltip'),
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
