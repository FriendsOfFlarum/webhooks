import type Mithril from 'mithril';
import ExtensionPage, { type ExtensionPageAttrs } from 'flarum/admin/components/ExtensionPage';
import type { TabItem } from 'flarum/common/components/Tabs';
import ItemList from 'flarum/common/utils/ItemList';
import type Webhook from '../models/Webhook';
export default class WebhooksPage extends ExtensionPage {
    /**
     * The webhooks the API listed. The store can also hold ones another admin has since deleted.
     */
    webhooks: Webhook[];
    status: 'loading' | 'loaded' | 'failed';
    oninit(vnode: Mithril.Vnode<ExtensionPageAttrs, this>): void;
    loadWebhooks(): Promise<void>;
    loadTags(): Promise<void>;
    pageTabItems(): ItemList<TabItem>;
    pageTabContent(tab: string, vnode: Mithril.VnodeDOM<ExtensionPageAttrs, this>): Mithril.Children;
    webhooksSections(): ItemList<Mithril.Children>;
    webhooksContent(): Mithril.Children;
    /**
     * Above the webhooks, if there are any.
     */
    noticeItems(): ItemList<Mithril.Children>;
    webhookItem(webhook: Webhook, index: number): Mithril.Children;
    /**
     * The button that had the focus went with the webhook.
     */
    protected focusAfterDelete(index: number): void;
    actionItems(): ItemList<Mithril.Children>;
    loadError(): Mithril.Children;
    addWebhook(): void;
}
