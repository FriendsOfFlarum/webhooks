import type Mithril from 'mithril';

import app from 'flarum/admin/app';
import Component, { type ComponentAttrs } from 'flarum/common/Component';
import Alert from 'flarum/common/components/Alert';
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
import validationMessage from '../utils/validationMessage';

export type TagsStatus = 'disabled' | 'loading' | 'loaded' | 'failed';

export interface SettingsListItemAttrs extends ComponentAttrs {
  webhook: Webhook;
  services: Record<string, string>;
  tagsStatus: TagsStatus;
  ondelete: (webhook: Webhook) => void;
}

export default class SettingsListItem extends Component<SettingsListItemAttrs> {
  /** What is typed in the URL field, which is saved once the field changes. */
  url!: Stream<string>;

  /** Values being saved, by attribute. */
  pending: Record<string, { value: unknown }> = {};

  /** Why the API refused a value, by attribute. */
  saveErrors: Record<string, string> = {};

  deleting = false;

  protected readonly saveErrorId = generateElementId();

  oninit(vnode: Mithril.Vnode<SettingsListItemAttrs, this>) {
    super.oninit(vnode);

    this.url = Stream(this.attrs.webhook.url());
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
        {...this.errorAttrs('service')}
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
        placeholder={extractText(app.translator.trans('fof-webhooks.admin.settings.help.url'))}
        aria-label={extractText(app.translator.trans('fof-webhooks.admin.settings.item.url_label'))}
        {...this.errorAttrs('url')}
      />,
      40
    );

    if (tagsStatus !== 'disabled') {
      items.add('tags', this.tagsButton(), 30);
    }

    items.add(
      'edit',
      <Tooltip text={app.translator.trans('fof-webhooks.admin.settings.item.edit_tooltip')}>
        <Button className="Button Button--icon Webhook-button" icon="fas fa-edit" onclick={this.edit.bind(this)} />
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
    const { tagsStatus } = this.attrs;

    return (
      <Tooltip text={app.translator.trans('fof-webhooks.admin.settings.item.edit_tags_button')}>
        <Button className="Button Webhook-tags" loading={!!this.pending.tagId} disabled={tagsStatus !== 'loaded'} onclick={this.editTags.bind(this)}>
          {this.tagsButtonLabel()}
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
    const saveErrors = Object.values(this.saveErrors);

    const add = (key: string, content: Mithril.Children, priority: number, attrs: Mithril.Attributes = {}) =>
      items.add(
        key,
        <Alert className="Webhook-error" type="error" dismissible={false} {...attrs}>
          {content}
        </Alert>,
        priority
      );

    if (saveErrors.length) {
      add('saveErrors', saveErrors.join(' '), 40, { id: this.saveErrorId, role: 'alert' });
    }

    if (!webhook.events().length) {
      add('disabled', app.translator.trans('fof-webhooks.admin.settings.help.disabled'), 30, { type: undefined });
    }

    // Written by the receiving service, not by us.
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

  protected errorAttrs(attribute: string): Mithril.Attributes {
    return this.saveErrors[attribute] ? { 'aria-invalid': 'true', 'aria-describedby': this.saveErrorId } : {};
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

    this.url(this.attrs.webhook.url());
  }

  async save(attribute: string, value: unknown) {
    const pending = { value };

    this.pending[attribute] = pending;
    delete this.saveErrors[attribute];

    try {
      await this.attrs.webhook.save({ [attribute]: value }, { errorHandler: this.onSaveError.bind(this, attribute) });
    } catch {
      // Shown by `onSaveError()` or core's alert.
    }

    // A newer value may be waiting for its turn.
    if (this.pending[attribute] === pending) delete this.pending[attribute];

    m.redraw();
  }

  protected onSaveError(attribute: string, error: RequestError): void | false {
    const message = validationMessage(error);

    // Leaves anything but a validation error to core's alert.
    if (!message) return false;

    this.saveErrors[attribute] = message;
  }

  async delete() {
    const { webhook, services, ondelete } = this.attrs;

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
      await webhook.delete({}, { errorHandler: (error: RequestError) => (this.isGone(error) ? undefined : false) });
      ondelete(webhook);
    } catch (error) {
      if (this.isGone(error as RequestError)) ondelete(webhook);
    }

    this.deleting = false;
    m.redraw();
  }

  /**
   * Whether another admin has already deleted the webhook.
   */
  protected isGone(error: RequestError): boolean {
    return error.status === 404;
  }
}
