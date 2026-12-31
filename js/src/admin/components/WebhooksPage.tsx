import type Mithril from 'mithril';

import app from 'flarum/admin/app';
import ExtensionPage, { type ExtensionPageAttrs } from 'flarum/admin/components/ExtensionPage';
import SettingsSection from 'flarum/admin/components/SettingsSection';
import Alert from 'flarum/common/components/Alert';
import Button from 'flarum/common/components/Button';
import Form from 'flarum/common/components/Form';
import Link from 'flarum/common/components/Link';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import Placeholder from 'flarum/common/components/Placeholder';
import type { TabItem } from 'flarum/common/components/Tabs';
import ItemList from 'flarum/common/utils/ItemList';

import WebhookListItem from './WebhookListItem';
import type Webhook from '../models/Webhook';
import { refreshTags } from '../utils/tags';

export default class WebhooksPage extends ExtensionPage {
  /**
   * The webhooks the API listed. The store can also hold ones another admin has since deleted.
   */
  webhooks: Webhook[] = [];
  status: 'loading' | 'loaded' | 'failed' = 'loading';

  oninit(vnode: Mithril.Vnode<ExtensionPageAttrs, this>) {
    super.oninit(vnode);

    this.loadWebhooks();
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

    if (this.status === 'loaded' && 'flarum-tags' in flarum.extensions) await this.loadTags();
  }

  async loadTags() {
    try {
      await refreshTags(this.webhooks.flatMap((webhook) => webhook.tagId()));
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
      webhooks.length ? this.noticeItems().toArray() : null,
      webhooks.length ? (
        <ul className="WebhookList">{webhooks.map(this.webhookItem.bind(this))}</ul>
      ) : (
        <Placeholder text={app.translator.trans('fof-webhooks.admin.webhooks.empty_text')} />
      ),
      <div className="WebhooksSection-actions">{this.actionItems().toArray()}</div>,
    ];
  }

  /**
   * Above the webhooks, if there are any.
   */
  noticeItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    if ((app.data.queueDriver || 'sync') === 'sync') {
      items.add(
        'syncQueue',
        <Alert
          className="WebhooksSection-queueNotice"
          type="warning"
          dismissible={false}
          icon="fas fa-hourglass-half"
          title={app.translator.trans('fof-webhooks.admin.notices.sync_queue_title')}
        >
          {app.translator.trans('fof-webhooks.admin.notices.sync_queue_text', {
            link: <Link href="https://docs.flarum.org/queue" external={true} target="_blank" />,
          })}
        </Alert>
      );
    }

    return items;
  }

  webhookItem(webhook: Webhook, index: number): Mithril.Children {
    return <WebhookListItem key={webhook.id()} webhook={webhook} ondeleted={() => this.focusAfterDelete(index)} />;
  }

  /**
   * The button that had the focus went with the webhook.
   */
  protected focusAfterDelete(index: number) {
    m.redraw.sync();

    if (document.activeElement !== document.body) return;

    const items = this.element.querySelectorAll('.WebhookListItem');
    const next = items[Math.min(index, items.length - 1)] ?? this.element.querySelector('.WebhooksSection-actions');

    next?.querySelector('button')?.focus();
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
