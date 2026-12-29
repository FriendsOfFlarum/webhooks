import type Mithril from 'mithril';
import FormModal, { type IFormModalAttrs } from 'flarum/common/components/FormModal';
import ItemList from 'flarum/common/utils/ItemList';
import Stream from 'flarum/common/utils/Stream';
import type Webhook from '../models/Webhook';
export interface WebhookEvent {
    /** The event's PHP class. */
    className: string;
    name: string;
}
export interface WebhookEditModalAttrs extends IFormModalAttrs {
    /** Left out to add a webhook. */
    webhook?: Webhook;
    oncreated?: (webhook: Webhook) => void;
}
export default class WebhookEditModal extends FormModal<WebhookEditModalAttrs> {
    protected static readonly isDismissibleViaBackdropClick: boolean;
    webhook: Webhook;
    service: Stream<string>;
    url: Stream<string>;
    events: Stream<string[]>;
    audience: Stream<'guests' | 'admins'>;
    tagIds: Stream<string[]>;
    includeTags: Stream<boolean>;
    name: Stream<string>;
    extraText: Stream<string>;
    usePlainText: Stream<boolean>;
    maxPostContentLength: Stream<string | number>;
    loadingTags: boolean;
    protected initialData?: Record<string, unknown>;
    oninit(vnode: Mithril.Vnode<WebhookEditModalAttrs, this>): void;
    className(): string;
    title(): string | any[];
    content(): JSX.Element;
    /**
     * A field added to one is saved once its value is in `submitData()`.
     */
    sections(): ItemList<Mithril.Children>;
    section(key: string, fields: ItemList<Mithril.Children>): Mithril.Children;
    connectionFields(): ItemList<Mithril.Children>;
    eventFields(): ItemList<Mithril.Children>;
    groupEvents(): Record<string, WebhookEvent[]>;
    eventGroupTitle(group: string): string;
    eventGroup(group: string, events: WebhookEvent[]): Mithril.Children;
    eventItems(group: string, events: WebhookEvent[]): ItemList<Mithril.Children>;
    toggleEvents(classNames: string[], enabled: boolean): void;
    filterFields(): ItemList<Mithril.Children>;
    tagsField(): Mithril.Children;
    chooseTags(): Promise<void>;
    messageFields(): ItemList<Mithril.Children>;
    isDirty(): boolean;
    submitData(): Record<string, unknown>;
    /**
     * Only what was changed is sent, so an old value the API no longer accepts doesn't block the rest.
     */
    protected changedData(): Record<string, unknown>;
    onsubmit(e: SubmitEvent): void;
    protected save(): Promise<void>;
}
