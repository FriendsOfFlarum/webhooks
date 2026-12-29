import type Mithril from 'mithril';

import app from 'flarum/admin/app';
import ExtensionPage, { type ExtensionPageAttrs } from 'flarum/admin/components/ExtensionPage';
import Alert from 'flarum/common/components/Alert';
import Button from 'flarum/common/components/Button';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import Placeholder from 'flarum/common/components/Placeholder';
import Select from 'flarum/common/components/Select';
import extractText from 'flarum/common/utils/extractText';
import generateElementId from 'flarum/common/utils/generateElementId';
import ItemList from 'flarum/common/utils/ItemList';
import type RequestError from 'flarum/common/utils/RequestError';
import Stream from 'flarum/common/utils/Stream';

import SettingsListItem, { type TagsStatus } from './SettingsListItem';
import type Webhook from '../models/Webhook';
import validationMessage from '../utils/validationMessage';

export default class WebhooksPage extends ExtensionPage {
  services!: Record<string, string>;

  /**
   * The webhooks the API listed. The store can also hold ones another admin has since deleted.
   */
  webhooks: Webhook[] = [];
  webhooksStatus: 'loading' | 'loaded' | 'failed' = 'loading';
  tagsStatus: TagsStatus = 'disabled';

  newWebhook!: {
    service: Stream<string>;
    url: Stream<string>;
    loading: boolean;
    error: string | null;
  };

  protected readonly newWebhookErrorId = generateElementId();

  oninit(vnode: Mithril.Vnode<ExtensionPageAttrs, this>) {
    super.oninit(vnode);

    const services = app.data['fof-webhooks.services'] as string[];

    this.services = Object.fromEntries(
      services.map((service) => [service, app.translator.trans(`fof-webhooks.admin.settings.services.${service}`, {}, true)])
    );

    this.newWebhook = { service: Stream(services[0]), url: Stream(''), loading: false, error: null };

    this.loadWebhooks();
    if ('flarum-tags' in flarum.extensions) this.loadTags();
  }

  async loadWebhooks() {
    this.webhooksStatus = 'loading';

    try {
      this.webhooks = [...(await app.store.find<Webhook[]>('fof-webhooks'))];
      this.webhooksStatus = 'loaded';
    } catch {
      this.webhooksStatus = 'failed';
    }

    m.redraw();
  }

  async loadTags() {
    this.tagsStatus = 'loading';

    try {
      await app.tagList.load(['parent']);
      this.tagsStatus = 'loaded';
    } catch {
      this.tagsStatus = 'failed';
    }

    m.redraw();
  }

  content() {
    return (
      <div className="WebhookContent">
        <div className="container">{this.contentItems().toArray()}</div>
      </div>
    );
  }

  contentItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add('settings', this.settingsForm(), 20);
    items.add('webhooks', <div className="Webhooks">{this.webhooksItems().toArray()}</div>, 10);

    return items;
  }

  webhooksItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'help',
      <div className="Webhooks-help">
        <p className="helpText">{app.translator.trans('fof-webhooks.admin.settings.help.general')}</p>
        {this.tagsStatus !== 'disabled' && <p className="helpText">{app.translator.trans('fof-webhooks.admin.settings.help.tags')}</p>}
      </div>,
      40
    );

    if (this.webhooksStatus === 'loading') {
      items.add('loading', <LoadingIndicator />, 20);

      return items;
    }

    if (this.webhooksStatus === 'failed') {
      items.add('loadError', this.loadError(), 20);

      return items;
    }

    if (this.tagsStatus === 'failed') {
      items.add('tagsError', this.tagsError(), 30);
    }

    items.add('list', <div className="Webhooks--Container">{this.webhooks.map(this.webhookRow.bind(this))}</div>, 20);
    items.add('create', this.createForm(), 10);

    return items;
  }

  webhookRow(webhook: Webhook): Mithril.Children {
    return (
      <SettingsListItem
        key={webhook.id()}
        webhook={webhook}
        services={this.services}
        tagsStatus={this.tagsStatus}
        ondelete={this.removeWebhook.bind(this)}
      />
    );
  }

  loadError(): Mithril.Children {
    return (
      <div className="Webhooks-loadError">
        <Placeholder text={app.translator.trans('fof-webhooks.admin.errors.load_failed')} />
        <Button className="Button" icon="fas fa-sync-alt" onclick={this.loadWebhooks.bind(this)}>
          {app.translator.trans('fof-webhooks.admin.settings.retry_button')}
        </Button>
      </div>
    );
  }

  tagsError(): Mithril.Children {
    return (
      <Alert
        className="Webhooks-tagsError"
        type="error"
        dismissible={false}
        controls={[
          <Button className="Button Button--link" onclick={this.loadTags.bind(this)}>
            {app.translator.trans('fof-webhooks.admin.settings.retry_button')}
          </Button>,
        ]}
      >
        {app.translator.trans('fof-webhooks.admin.errors.tags_load_failed')}
      </Alert>
    );
  }

  createForm(): Mithril.Children {
    return (
      <form className="Webhooks--row Webhooks--create" onsubmit={this.addWebhook.bind(this)}>
        <div className="Webhook-input">{this.newWebhookItems().toArray()}</div>

        {!!this.newWebhook.error && (
          <Alert id={this.newWebhookErrorId} className="Webhook-error" type="error" role="alert" dismissible={false}>
            {this.newWebhook.error}
          </Alert>
        )}
      </form>
    );
  }

  newWebhookItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'service',
      <Select
        options={this.services}
        value={this.newWebhook.service()}
        onchange={this.newWebhook.service}
        aria-label={extractText(app.translator.trans('fof-webhooks.admin.settings.item.service_label'))}
      />,
      30
    );

    items.add(
      'url',
      <input
        className="FormControl Webhook-url"
        type="url"
        required
        placeholder={extractText(app.translator.trans('fof-webhooks.admin.settings.help.url'))}
        aria-label={extractText(app.translator.trans('fof-webhooks.admin.settings.item.url_label'))}
        aria-invalid={this.newWebhook.error ? 'true' : undefined}
        aria-describedby={this.newWebhook.error ? this.newWebhookErrorId : undefined}
        bidi={this.newWebhook.url}
      />,
      20
    );

    items.add(
      'submit',
      <Button type="submit" loading={this.newWebhook.loading} className="Button Button--success Webhook-button" icon="fas fa-plus">
        {app.translator.trans('fof-webhooks.admin.settings.item.create_button')}
      </Button>,
      10
    );

    return items;
  }

  async addWebhook(e: SubmitEvent) {
    e.preventDefault();

    if (this.newWebhook.loading) return;

    this.newWebhook.loading = true;
    this.newWebhook.error = null;

    try {
      const webhook = await app.store
        .createRecord<Webhook>('fof-webhooks')
        .save(this.newWebhookData(), { errorHandler: this.onCreateError.bind(this) });

      this.webhooks.push(webhook);
      this.newWebhook.url('');
    } catch {
      // Shown by `onCreateError()` or core's alert.
    }

    this.newWebhook.loading = false;
    m.redraw();
  }

  newWebhookData(): Record<string, unknown> {
    return { service: this.newWebhook.service(), url: this.newWebhook.url() };
  }

  protected onCreateError(error: RequestError): void | false {
    this.newWebhook.error = validationMessage(error);

    // Leaves anything but a validation error to core's alert.
    if (!this.newWebhook.error) return false;
  }

  removeWebhook(webhook: Webhook) {
    this.webhooks = this.webhooks.filter((other) => other !== webhook);
  }
}
