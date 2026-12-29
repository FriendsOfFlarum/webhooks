import type Mithril from 'mithril';

import app from 'flarum/admin/app';
import ExtensionPage, { type ExtensionPageAttrs } from 'flarum/admin/components/ExtensionPage';
import SettingsSection from 'flarum/admin/components/SettingsSection';
import Button from 'flarum/common/components/Button';
import Form from 'flarum/common/components/Form';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import Placeholder from 'flarum/common/components/Placeholder';
import type { TabItem } from 'flarum/common/components/Tabs';
import ItemList from 'flarum/common/utils/ItemList';

import WebhookListItem from './WebhookListItem';
import type Webhook from '../models/Webhook';

export default class WebhooksPage extends ExtensionPage {
  /**
   * The webhooks the API listed. The store can also hold ones another admin has since deleted.
   */
  webhooks: Webhook[] = [];
  status: 'loading' | 'loaded' | 'failed' = 'loading';
  tagsLoaded = false;

  oninit(vnode: Mithril.Vnode<ExtensionPageAttrs, this>) {
    super.oninit(vnode);

    this.loadWebhooks();
    if ('flarum-tags' in flarum.extensions) this.loadTags();
  }

  async loadWebhooks() {
    this.status = 'loading';

    try {
      this.webhooks = [...(await app.store.find<Webhook[]>('fof-webhooks'))];
      this.status = 'loaded';
    } catch {
      this.status = 'failed';
    }

    m.redraw();
  }

  async loadTags() {
    try {
      await app.tagList.load(['parent']);
      this.tagsLoaded = true;
    } catch {
      // Shown by core's alert. The list then says how many tags there are instead of which.
    }

    m.redraw();
  }

  pageTabItems(): ItemList<TabItem> {
    const items = super.pageTabItems();

    items.add('webhooks', { id: 'webhooks', label: app.translator.trans('fof-webhooks.admin.tabs.webhooks'), icon: 'fas fa-satellite-dish' }, 100);

    return items;
  }

  pageTabContent(tab: string, vnode: Mithril.VnodeDOM<ExtensionPageAttrs, this>): Mithril.Children {
    if (tab !== 'webhooks') return super.pageTabContent(tab, vnode);

    return (
      <div className="ExtensionPage-settings">
        <Form className="AdminPage-settingsForm AdminPage-settingsForm--sectioned">{this.webhooksSections().toArray()}</Form>
      </div>
    );
  }

  webhooksSections(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'webhooks',
      <SettingsSection
        id="fof-webhooks-section-webhooks"
        className="WebhooksSection"
        icon="fas fa-satellite-dish"
        label={app.translator.trans('fof-webhooks.admin.sections.webhooks.label')}
        description={app.translator.trans('fof-webhooks.admin.sections.webhooks.description')}
      >
        {this.webhooksContent()}
      </SettingsSection>
    );

    return items;
  }

  webhooksContent(): Mithril.Children {
    if (this.status === 'loading') return <LoadingIndicator />;
    if (this.status === 'failed') return this.loadError();

    const webhooks = this.webhooks.filter((webhook) => webhook.exists);

    return [
      webhooks.length ? (
        <ul className="WebhookList">{webhooks.map(this.webhookItem.bind(this))}</ul>
      ) : (
        <Placeholder text={app.translator.trans('fof-webhooks.admin.webhooks.empty_text')} />
      ),
      <div className="WebhooksSection-actions">{this.actionItems().toArray()}</div>,
    ];
  }

  webhookItem(webhook: Webhook): Mithril.Children {
    return <WebhookListItem key={webhook.id()} webhook={webhook} tagsLoaded={this.tagsLoaded} />;
  }

  actionItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'add',
      <Button className="Button Button--primary" icon="fas fa-plus" onclick={this.addWebhook.bind(this)}>
        {app.translator.trans('fof-webhooks.admin.webhooks.add_button')}
      </Button>
    );

    return items;
  }

  loadError(): Mithril.Children {
    return (
      <div className="WebhooksSection-loadError">
        <Placeholder text={app.translator.trans('fof-webhooks.admin.errors.load_failed')} />
        <Button className="Button" icon="fas fa-sync-alt" onclick={this.loadWebhooks.bind(this)}>
          {app.translator.trans('fof-webhooks.admin.webhooks.retry_button')}
        </Button>
      </div>
    );
  }

  addWebhook() {
    app.modal.show(() => import('./WebhookEditModal'), { oncreated: (webhook: Webhook) => this.webhooks.push(webhook) });
  }
}
