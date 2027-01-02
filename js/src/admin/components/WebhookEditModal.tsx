import type Mithril from 'mithril';

import app from 'flarum/admin/app';
import Button from 'flarum/common/components/Button';
import FieldSet from 'flarum/common/components/FieldSet';
import Form from 'flarum/common/components/Form';
import FormGroup from 'flarum/common/components/FormGroup';
import FormModal, { type IFormModalAttrs } from 'flarum/common/components/FormModal';
import Switch from 'flarum/common/components/Switch';
import Group from 'flarum/common/models/Group';
import extractText from 'flarum/common/utils/extractText';
import ItemList from 'flarum/common/utils/ItemList';
import Stream from 'flarum/common/utils/Stream';
import { generateRandomString } from 'flarum/common/utils/string';

import type Tag from 'ext:flarum/tags/common/models/Tag';

import type Webhook from '../models/Webhook';
import { registeredEvents } from '../utils/events';
import { serviceHelp, serviceName, services, translated } from '../utils/services';
import { findTags, isDeleted, refreshTags, tagsKnown, tagsText } from '../utils/tags';

const EVENT_GROUP_PRIORITIES: Record<string, number> = {
  'flarum.discussion': 50,
  'flarum.post': 40,
  'flarum.approval': 30,
  'flarum.tags': 28,
  'flarum.lock': 26,
  'flarum.sticky': 24,
  'flarum.user': 20,
  'flarum.group': 10,
};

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
  // A long form is easily lost to a stray click.
  protected static readonly isDismissibleViaBackdropClick: boolean = false;

  webhook!: Webhook;

  service!: Stream<string>;
  url!: Stream<string>;
  /** Blank unless it is being set: the stored one can't be read. */
  secret!: Stream<string>;
  removingSecret!: Stream<boolean>;
  events!: Stream<string[]>;
  audience!: Stream<'guests' | 'admins'>;
  tagIds!: Stream<string[]>;
  includeTags!: Stream<boolean>;
  name!: Stream<string>;
  extraText!: Stream<string>;
  usePlainText!: Stream<boolean>;
  maxPostContentLength!: Stream<string | number>;

  loadingTags = false;

  /**
   * Unlike `webhook.exists`, it stays the same while the form closes after adding one.
   */
  protected adding!: boolean;

  protected initialData?: Record<string, unknown>;

  oninit(vnode: Mithril.Vnode<WebhookEditModalAttrs, this>) {
    super.oninit(vnode);

    const webhook = (this.webhook = this.attrs.webhook ?? app.store.createRecord<Webhook>('fof-webhooks'));

    this.adding = !webhook.exists;

    this.service = Stream(webhook.service() ?? services()[0]);
    this.url = Stream(webhook.url() ?? '');
    this.secret = Stream('');
    this.removingSecret = Stream(false);
    this.events = Stream(webhook.events());
    this.audience = Stream(webhook.isPublic() ? 'guests' : 'admins');
    this.tagIds = Stream(webhook.tagId());
    this.includeTags = Stream(webhook.includeTags());
    this.name = Stream(webhook.name() ?? '');
    this.extraText = Stream(webhook.extraText() ?? '');
    this.usePlainText = Stream(webhook.usePlainText());
    this.maxPostContentLength = Stream<string | number>(webhook.maxPostContentLength() || '');
  }

  className() {
    return 'WebhookEditModal Modal--medium';
  }

  title() {
    return app.translator.trans(`fof-webhooks.admin.modal.${this.adding ? 'add' : 'edit'}_title`);
  }

  content() {
    return (
      <div className="Modal-body">
        <Form>{this.sections().toArray()}</Form>
      </div>
    );
  }

  /**
   * A field added to one is saved once its value is in `submitData()`.
   */
  sections(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    const dirty = this.isDirty();

    items.add('connection', this.section('connection', this.connectionFields()), 50);
    items.add('events', this.section('events', this.eventFields()), 40);
    items.add('filters', this.section('filters', this.filterFields()), 30);
    items.add('message', this.section('message', this.messageFields()), 20);

    items.add(
      'submit',
      <div className="Form-group Form-controls">
        <Button type="submit" className="Button Button--primary" loading={this.loading} disabled={!dirty && !this.adding}>
          {app.translator.trans(`fof-webhooks.admin.modal.${this.adding ? 'add' : 'save'}_button`)}
        </Button>
      </div>,
      -10
    );

    return items;
  }

  section(key: string, fields: ItemList<Mithril.Children>): Mithril.Children {
    return (
      <FieldSet
        className={`WebhookEditModal-section WebhookEditModal-${key}`}
        label={extractText(app.translator.trans(`fof-webhooks.admin.modal.${key}_heading`))}
        description={translated(`fof-webhooks.admin.modal.${key}_description`) ?? undefined}
      >
        {fields.toArray()}
      </FieldSet>
    );
  }

  connectionFields(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    const available = [...new Set([...services(), this.webhook.service() ?? this.service()])];
    // A stored URL that isn't valid would keep the browser from submitting any other change.
    const checkUrl = !this.webhook.exists || 'url' in this.changedData();

    items.add(
      'service',
      <FormGroup
        type="select"
        name="service"
        stream={this.service}
        options={Object.fromEntries(available.map((service) => [service, serviceName(service)]))}
        default={available[0]}
        label={app.translator.trans('fof-webhooks.admin.modal.service_label')}
      />,
      20
    );

    items.add(
      'url',
      <FormGroup
        type={checkUrl ? 'url' : 'text'}
        inputmode="url"
        name="url"
        required={checkUrl}
        placeholder="https://"
        stream={this.url}
        label={app.translator.trans('fof-webhooks.admin.modal.url_label')}
        help={serviceHelp(this.service())}
      />,
      10
    );

    if (this.sendsData()) items.add('secret', this.secretField(), 0);

    return items;
  }

  /**
   * Whether the service gets the events as data, rather than as messages for people to read.
   */
  protected sendsData(): boolean {
    return this.service() === 'json';
  }

  secretField(): Mithril.Children {
    const hasSecret = this.webhook.hasSecret();
    const removing = this.newSecret() === null;

    return (
      <div className="WebhookEditModal-secret">
        <FormGroup
          type="text"
          name="secret"
          stream={this.secret}
          dir="ltr"
          autocomplete="off"
          autocapitalize="off"
          spellcheck={false}
          minlength="16"
          placeholder={hasSecret && !removing ? extractText(app.translator.trans('fof-webhooks.admin.modal.secret_placeholder')) : ''}
          label={app.translator.trans('fof-webhooks.admin.modal.secret_label')}
          help={app.translator.trans('fof-webhooks.admin.modal.secret_help')}
        />
        <div className="WebhookEditModal-secretActions">{this.secretActions().toArray()}</div>
        <div className="WebhookEditModal-secretNotice" role="status">
          {this.newSecret()
            ? app.translator.trans('fof-webhooks.admin.modal.new_secret_text')
            : removing && app.translator.trans('fof-webhooks.admin.modal.removing_secret_text')}
        </div>
      </div>
    );
  }

  secretActions(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'generate',
      <Button className="Button" icon="fas fa-key" disabled={this.loading} onclick={this.generateSecret.bind(this)}>
        {app.translator.trans('fof-webhooks.admin.modal.generate_secret_button')}
      </Button>,
      20
    );

    if (this.webhook.hasSecret() && !this.newSecret()) {
      items.add(
        'remove',
        <Button className="Button Button--link" disabled={this.loading} onclick={this.toggleRemovingSecret.bind(this)}>
          {app.translator.trans(`fof-webhooks.admin.modal.${this.removingSecret() ? 'keep' : 'remove'}_secret_button`)}
        </Button>,
        10
      );
    }

    return items;
  }

  /**
   * Null to remove the stored one, undefined to keep it.
   */
  protected newSecret(): string | null | undefined {
    return this.secret().trim() || (this.removingSecret() ? null : undefined);
  }

  toggleRemovingSecret() {
    this.removingSecret(!this.removingSecret());
  }

  generateSecret() {
    this.secret(generateRandomString(64));
    m.redraw.sync();

    // Ready to be copied.
    this.element.querySelector<HTMLInputElement>('[name="secret"]')?.select();
  }

  eventFields(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    const groups = this.groupEvents();

    Object.keys(groups)
      .sort((a, b) => this.eventGroupTitle(a).localeCompare(this.eventGroupTitle(b)))
      .forEach((group) => items.add(group, this.eventGroup(group, groups[group]), EVENT_GROUP_PRIORITIES[group]));

    const unavailable = this.unavailableEvents();

    if (unavailable.length) items.add('unavailable', this.eventGroup('unavailable', unavailable), -10);

    return items;
  }

  groupEvents(): Record<string, WebhookEvent[]> {
    const groups: Record<string, WebhookEvent[]> = {};

    registeredEvents().forEach((className) => {
      const { group, name } = this.parseEvent(className);

      (groups[group] ??= []).push({ className, name: this.translatedEvent(group, name) ?? name });
    });

    return groups;
  }

  protected parseEvent(className: string): { group: string; name: string } {
    const match = /^(.+?)\\Events?\\([a-z]+)$/i.exec(className);

    return match ? { group: match[1].toLowerCase().replace(/\\/g, '.'), name: match[2] } : { group: 'other', name: className };
  }

  protected translatedEvent(group: string, name: string): string | null {
    return translated(`fof-webhooks.admin.settings.actions.${group}.${name.toLowerCase()}`);
  }

  /**
   * Events the webhook was given by an extension that is disabled now. They stay in the form
   * when switched off, so that can be undone until it is saved.
   */
  unavailableEvents(): WebhookEvent[] {
    const events = new Set([...this.webhook.events(), ...this.events()]);

    return [...events]
      .filter((className) => !registeredEvents().includes(className))
      .map((className) => {
        const { group, name } = this.parseEvent(className);

        return { className, name: this.translatedEvent(group, name) ?? className };
      });
  }

  eventGroupTitle(group: string): string {
    return translated(`fof-webhooks.admin.settings.actions.${group}.title`) ?? group;
  }

  eventGroup(group: string, events: WebhookEvent[]): Mithril.Children {
    const title = this.eventGroupTitle(group);
    const all = events.every(({ className }) => this.events().includes(className));
    const help = translated(`fof-webhooks.admin.settings.actions.${group}.help`);
    const toggle = extractText(app.translator.trans(`fof-webhooks.admin.modal.${all ? 'clear' : 'select'}_all_button`));

    return (
      <div className="WebhookEditModal-eventGroup" role="group" aria-label={title}>
        <div className="WebhookEditModal-eventGroupHeader">
          <h4>{title}</h4>
          <Button
            className="Button Button--link"
            aria-label={`${title}: ${toggle}`}
            onclick={() =>
              this.toggleEvents(
                events.map(({ className }) => className),
                !all
              )
            }
          >
            {toggle}
          </Button>
        </div>
        {help && <div className="helpText">{help}</div>}
        {this.eventItems(group, events).toArray()}
      </div>
    );
  }

  eventItems(group: string, events: WebhookEvent[]): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    events.forEach(({ className, name }) =>
      items.add(
        className,
        <Switch state={this.events().includes(className)} onchange={(enabled: boolean) => this.toggleEvents([className], enabled)}>
          {name}
        </Switch>
      )
    );

    return items;
  }

  toggleEvents(classNames: string[], enabled: boolean) {
    const others = this.events().filter((event) => !classNames.includes(event));

    this.events(enabled ? [...others, ...classNames] : others);
  }

  filterFields(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'audience',
      <FormGroup
        type="select"
        name="groupId"
        stream={this.audience}
        options={{
          guests: extractText(app.translator.trans('fof-webhooks.admin.modal.audience_guests_option')),
          admins: extractText(app.translator.trans('fof-webhooks.admin.modal.audience_admins_option')),
        }}
        default="guests"
        label={app.translator.trans('fof-webhooks.admin.modal.audience_label')}
        help={app.translator.trans('fof-webhooks.admin.modal.audience_help')}
      />,
      20
    );

    if ('flarum-tags' in flarum.extensions || this.webhook.tagId().length) items.add('tags', this.tagsField(), 10);

    return items;
  }

  tagsField(): Mithril.Children {
    const enabled = 'flarum-tags' in flarum.extensions;
    const label = extractText(app.translator.trans('fof-webhooks.admin.modal.tags_label'));
    const deleted = enabled ? this.tagIds().filter(isDeleted) : [];

    return (
      <div className="Form-group" role="group" aria-label={label}>
        <label aria-hidden="true">{label}</label>
        <div className="helpText">{app.translator.trans(`fof-webhooks.admin.modal.tags_${enabled ? '' : 'disabled_'}help`)}</div>
        <div className="WebhookEditModal-tags">
          <span>{tagsText(this.tagIds())}</span>
          {enabled ? this.chooseTagsButton() : this.anyTagButton()}
        </div>
        {!!deleted.length && this.deletedTagsNotice(deleted)}
      </div>
    );
  }

  chooseTagsButton(): Mithril.Children {
    return (
      <Button className="Button" icon="fas fa-tags" loading={this.loadingTags} disabled={this.loading} onclick={this.chooseTags.bind(this)}>
        {app.translator.trans('fof-webhooks.admin.modal.choose_tags_button')}
      </Button>
    );
  }

  /**
   * Without the Tags extension there are no tags to choose from, only the stored restriction to remove.
   */
  anyTagButton(): Mithril.Children {
    return (
      <Button className="Button" disabled={this.loading} onclick={this.toggleRemovingTags.bind(this)}>
        {app.translator.trans(`fof-webhooks.admin.modal.${this.tagIds().length ? 'remove' : 'keep'}_tags_button`)}
      </Button>
    );
  }

  toggleRemovingTags() {
    this.tagIds(this.tagIds().length ? [] : this.webhook.tagId());
  }

  deletedTagsNotice(ids: string[]): Mithril.Children {
    return (
      <div className="WebhookEditModal-deletedTags">
        <span>{app.translator.trans('fof-webhooks.admin.modal.deleted_tags_text', { count: ids.length })}</span>
        <Button className="Button Button--link" disabled={this.loading} onclick={() => this.removeTags(ids)}>
          {app.translator.trans('fof-webhooks.admin.modal.remove_deleted_tags_button', { count: ids.length })}
        </Button>
      </div>
    );
  }

  removeTags(ids: string[]) {
    this.tagIds(this.tagIds().filter((id) => !ids.includes(id)));

    // The button that had the focus goes with the notice.
    this.element.querySelector<HTMLElement>('.WebhookEditModal-tags button')?.focus();
  }

  async chooseTags() {
    const component = () => import('ext:flarum/tags/common/components/TagSelectionModal');

    this.loadingTags = true;

    try {
      const ids = this.tagIds();

      // The picker only shows tags that are loaded, which one another admin just added may not be.
      // A failure to load the component is left to `show()`, which reports it.
      await Promise.all([tagsKnown(ids) ? app.tagList.load(['parent']) : refreshTags(ids), component().catch(() => {})]);

      // This form was closed, or submitted, in the meantime.
      if (this.isDismissed() || this.loading) return;

      const selectedTags = findTags(this.tagIds());
      // Without the last of its tags, a webhook is sent everything, so ones the picker can't show stay.
      const hiddenIds = this.tagIds().filter((id) => !selectedTags.some((tag) => tag.id() === id));

      await app.modal.show(
        component,
        {
          selectedTags,
          selectableTags: (tags: Tag[]) => tags.filter((tag) => !isDeleted(tag.id()!)),
          onsubmit: (tags: Tag[]) => this.tagIds([...hiddenIds, ...tags.map((tag) => tag.id()!)]),
        },
        true
      );
    } catch {
      // Shown by core's alert.
    } finally {
      this.loadingTags = false;
      m.redraw();
    }
  }

  messageFields(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    const data = this.sendsData();

    items.add(
      'name',
      <FormGroup
        type="text"
        name="name"
        stream={this.name}
        placeholder={data ? undefined : app.forum.attribute('title')}
        label={app.translator.trans('fof-webhooks.admin.modal.name_label')}
        help={app.translator.trans(`fof-webhooks.admin.modal.name_${data ? 'data_' : ''}help`)}
      />,
      50
    );

    if (!data) {
      items.add(
        'extraText',
        <FormGroup
          type="text"
          name="extraText"
          stream={this.extraText}
          label={app.translator.trans('fof-webhooks.admin.modal.extra_text_label')}
          help={app.translator.trans('fof-webhooks.admin.modal.extra_text_help')}
        />,
        40
      );
    }

    items.add(
      'maxPostContentLength',
      <FormGroup
        type="number"
        min="0"
        name="maxPostContentLength"
        stream={this.maxPostContentLength}
        placeholder={extractText(app.translator.trans('fof-webhooks.admin.modal.max_post_content_length_placeholder'))}
        label={app.translator.trans('fof-webhooks.admin.modal.max_post_content_length_label')}
        help={app.translator.trans('fof-webhooks.admin.modal.max_post_content_length_help')}
      />,
      30
    );

    items.add(
      'usePlainText',
      <FormGroup
        type="boolean"
        stream={this.usePlainText}
        label={app.translator.trans('fof-webhooks.admin.modal.use_plain_text_label')}
        help={app.translator.trans('fof-webhooks.admin.modal.use_plain_text_help')}
      />,
      20
    );

    if ('flarum-tags' in flarum.extensions && (data || this.tagIds().length)) {
      items.add(
        'includeTags',
        <FormGroup
          type="boolean"
          stream={this.includeTags}
          label={app.translator.trans(`fof-webhooks.admin.modal.include_tags_${data ? 'data_' : ''}label`)}
          help={app.translator.trans(`fof-webhooks.admin.modal.include_tags_${data ? 'data_' : ''}help`)}
        />,
        10
      );
    }

    return items;
  }

  isDirty(): boolean {
    return Object.keys(this.changedData()).length > 0;
  }

  submitData(): Record<string, unknown> {
    const secret = this.newSecret();

    return {
      service: this.service(),
      url: this.url().trim(),
      ...(this.sendsData() && secret !== undefined && { secret }),
      events: [...this.events()].sort(),
      groupId: Number(this.audience() === 'admins' ? Group.ADMINISTRATOR_ID : Group.GUEST_ID),
      tagId: [...this.tagIds()].sort(),
      includeTags: this.includeTags(),
      name: this.name(),
      extraText: this.extraText(),
      usePlainText: this.usePlainText(),
      maxPostContentLength: Number(this.maxPostContentLength()) || 0,
    };
  }

  /**
   * What to send for a webhook that exists: an old value the API no longer accepts doesn't block the rest.
   */
  protected changedData(): Record<string, unknown> {
    const data = this.submitData();

    // Taken on the first draw rather than in `oninit()`, which other extensions add their fields after.
    this.initialData ??= data;

    return Object.fromEntries(Object.entries(data).filter(([key, value]) => JSON.stringify(value) !== JSON.stringify(this.initialData![key])));
  }

  onsubmit(e: SubmitEvent) {
    e.preventDefault();

    this.loading = true;
    this.alertAttrs = null;

    this.save().then(() => {
      if (this.isDirty()) {
        this.adding = false;

        return this.loaded();
      }

      this.hide();
      m.redraw();
    }, this.loaded.bind(this));
  }

  protected async save() {
    const options = { errorHandler: this.onerror.bind(this) };
    // A new webhook gets everything the form shows, as the server's defaults can be others.
    const data = this.webhook.exists ? this.changedData() : this.submitData();

    if (this.webhook.exists) {
      await this.webhook.save(data, options);
    } else {
      this.webhook = await this.webhook.save(data, options);
      this.attrs.oncreated?.(this.webhook);
    }

    const { secret, ...stored } = data;

    Object.assign(this.initialData!, stored);

    if (secret !== undefined && secret === this.newSecret()) {
      this.secret('');
      this.removingSecret(false);
    }
  }
}
