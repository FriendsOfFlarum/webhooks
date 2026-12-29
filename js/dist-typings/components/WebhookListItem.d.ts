import type Mithril from 'mithril';
import Component, { type ComponentAttrs } from 'flarum/common/Component';
import ItemList from 'flarum/common/utils/ItemList';
import type Webhook from '../models/Webhook';
export interface WebhookListItemAttrs extends ComponentAttrs {
    webhook: Webhook;
    tagsLoaded: boolean;
}
export default class WebhookListItem extends Component<WebhookListItemAttrs> {
    deleting: boolean;
    view(): JSX.Element;
    icon(): string;
    title(): string;
    /**
     * Tells it apart from others with the same title, for labels read or shown on their own.
     */
    fullTitle(): string;
    /**
     * Enough to tell webhooks apart: whoever has the whole URL can post with it.
     */
    shortUrl(url?: string): string;
    infoItems(): ItemList<Mithril.Children>;
    protected info(icon: string, content: Mithril.Children): Mithril.Children;
    tagsText(): Mithril.Children;
    actionItems(): ItemList<Mithril.Children>;
    alertItems(): ItemList<Mithril.Children>;
    edit(): void;
    delete(): Promise<void>;
}
