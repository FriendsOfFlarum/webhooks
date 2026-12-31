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
    /** Blank unless it is being set: the stored one can't be read. */
    secret: Stream<string>;
    removingSecret: Stream<boolean>;
    events: Stream<string[]>;
    audience: Stream<'guests' | 'admins'>;
    tagIds: Stream<string[]>;
    includeTags: Stream<boolean>;
    name: Stream<string>;
    extraText: Stream<string>;
    usePlainText: Stream<boolean>;
    maxPostContentLength: Stream<string | number>;
    loadingTags: boolean;
    /**
     * Unlike `webhook.exists`, it stays the same while the form closes after adding one.
     */
    protected adding: boolean;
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
    /**
     * Whether the service gets the events as data, rather than as messages for people to read.
     */
    protected sendsData(): boolean;
    secretField(): Mithril.Children;
    secretActions(): ItemList<Mithril.Children>;
    /**
     * Null to remove the stored one, undefined to keep it.
     */
    protected newSecret(): string | null | undefined;
    toggleRemovingSecret(): void;
    generateSecret(): void;
    eventFields(): ItemList<Mithril.Children>;
    groupEvents(): Record<string, WebhookEvent[]>;
    protected parseEvent(className: string): {
        group: string;
        name: string;
    };
    protected translatedEvent(group: string, name: string): string | null;
    /**
     * Events the webhook was given by an extension that is disabled now. They stay in the form
     * when switched off, so that can be undone until it is saved.
     */
    unavailableEvents(): WebhookEvent[];
    eventGroupTitle(group: string): string;
    eventGroup(group: string, events: WebhookEvent[]): Mithril.Children;
    eventItems(group: string, events: WebhookEvent[]): ItemList<Mithril.Children>;
    toggleEvents(classNames: string[], enabled: boolean): void;
    filterFields(): ItemList<Mithril.Children>;
    tagsField(): Mithril.Children;
    chooseTagsButton(): Mithril.Children;
    /**
     * Without the Tags extension there are no tags to choose from, only the stored restriction to remove.
     */
    anyTagButton(): Mithril.Children;
    toggleRemovingTags(): void;
    deletedTagsNotice(ids: string[]): Mithril.Children;
    removeTags(ids: string[]): void;
    chooseTags(): Promise<void>;
    messageFields(): ItemList<Mithril.Children>;
    isDirty(): boolean;
    submitData(): Record<string, unknown>;
    /**
     * What to send for a webhook that exists: an old value the API no longer accepts doesn't block the rest.
     */
    protected changedData(): Record<string, unknown>;
    onsubmit(e: SubmitEvent): void;
    protected save(): Promise<void>;
}
