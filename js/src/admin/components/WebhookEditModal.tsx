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

import tagsLabel from 'ext:flarum/tags/common/helpers/tagsLabel';
import type Tag from 'ext:flarum/tags/common/models/Tag';

import type Webhook from '../models/Webhook';
import { findTags } from '../utils/tags';
import { serviceHelp, serviceName, services, translated } from '../utils/services';

const EVENT_GROUP_PRIORITIES: Record<string, number> = {
  'flarum.discussion': 50,
  'flarum.post': 40,
  'flarum.approval': 30,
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
  events!: Stream<string[]>;
  audience!: Stream<'guests' | 'admins'>;
  tagIds!: Stream<string[]>;
  includeTags!: Stream<boolean>;
  name!: Stream<string>;
  extraText!: Stream<string>;
  usePlainText!: Stream<boolean>;
  maxPostContentLength!: Stream<string | number>;

  loadingTags = false;

  protected initialData?: Record<string, unknown>;

  oninit(vnode: Mithril.Vnode<WebhookEditModalAttrs, this>) {
    super.oninit(vnode);

    const webhook = (this.webhook = this.attrs.webhook ?? app.store.createRecord<Webhook>('fof-webhooks'));

    this.service = Stream(webhook.service() ?? services()[0]);
    this.url = Stream(webhook.url() ?? '');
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
    return app.translator.trans(`fof-webhooks.admin.modal.${this.webhook.exists ? 'edit' : 'add'}_title`);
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
        <Button type="submit" className="Button Button--primary" loading={this.loading} disabled={!dirty && this.webhook.exists}>
          {app.translator.trans(`fof-webhooks.admin.modal.${this.webhook.exists ? 'save' : 'add'}_button`)}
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
        type="url"
        name="url"
        required
        placeholder="https://"
        stream={this.url}
        label={app.translator.trans('fof-webhooks.admin.modal.url_label')}
        help={serviceHelp(this.service())}
      />,
      10
    );

    return items;
  }

  eventFields(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    const groups = this.groupEvents();

    Object.keys(groups)
      .sort((a, b) => this.eventGroupTitle(a).localeCompare(this.eventGroupTitle(b)))
      .forEach((group) => items.add(group, this.eventGroup(group, groups[group]), EVENT_GROUP_PRIORITIES[group]));

    return items;
  }

  groupEvents(): Record<string, WebhookEvent[]> {
    const groups: Record<string, WebhookEvent[]> = {};

    (app.data['fof-webhooks.events'] as string[]).forEach((className) => {
      const match = /^(.+?)\\Events?\\([a-z]+)$/i.exec(className);
      const group = match ? match[1].toLowerCase().replace(/\\/g, '.') : 'other';

      (groups[group] ??= []).push({ className, name: match?.[2] ?? className });
    });

    return groups;
  }

  eventGroupTitle(group: string): string {
    return translated(`fof-webhooks.admin.settings.actions.${group}.title`) ?? group;
  }

  eventGroup(group: string, events: WebhookEvent[]): Mithril.Children {
    const title = this.eventGroupTitle(group);
    const all = events.every(({ className }) => this.events().includes(className));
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
          {translated(`fof-webhooks.admin.settings.actions.${group}.${name.toLowerCase()}`) ?? name}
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

    if ('flarum-tags' in flarum.extensions) items.add('tags', this.tagsField(), 10);

    return items;
  }

  tagsField(): Mithril.Children {
    const label = extractText(app.translator.trans('fof-webhooks.admin.modal.tags_label'));
    const tags = findTags(this.tagIds());
    const count = this.tagIds().length;
    const action = extractText(app.translator.trans('fof-webhooks.admin.modal.choose_tags_button'));

    return (
      <div className="Form-group" role="group" aria-label={label}>
        <label aria-hidden="true">{label}</label>
        <div className="helpText">{app.translator.trans('fof-webhooks.admin.modal.tags_help')}</div>
        <div className="WebhookEditModal-tags">
          <span>
            {tags.length ? tagsLabel(tags) : app.translator.trans(`fof-webhooks.admin.webhooks.${count ? 'tags' : 'any_tag'}_text`, { count })}
          </span>
          <Button className="Button" icon="fas fa-tags" loading={this.loadingTags} disabled={this.loading} onclick={this.chooseTags.bind(this)}>
            {action}
          </Button>
        </div>
      </div>
    );
  }

  async chooseTags() {
    const component = () => import('ext:flarum/tags/common/components/TagSelectionModal');

    this.loadingTags = true;

    try {
      // Without the tags, the current selection would look empty and be lost on submitting.
      // A failure to load the component is left to `show()`, which reports it.
      await Promise.all([app.tagList.load(['parent']), component().catch(() => {})]);

      // This form was closed (it fades out first), or submitted, in the meantime.
      if (!this.element.isConnected || this.element.classList.contains('out') || this.loading) return;

      await app.modal.show(
        component,
        {
          selectedTags: findTags(this.tagIds()),
          onsubmit: (tags: Tag[]) => this.tagIds(tags.map((tag) => tag.id()!)),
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

    items.add(
      'name',
      <FormGroup
        type="text"
        name="name"
        stream={this.name}
        placeholder={app.forum.attribute('title')}
        label={app.translator.trans('fof-webhooks.admin.modal.name_label')}
        help={app.translator.trans('fof-webhooks.admin.modal.name_help')}
      />,
      50
    );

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

    if ('flarum-tags' in flarum.extensions && this.tagIds().length && this.service() !== 'microsoft-teams') {
      items.add(
        'includeTags',
        <FormGroup
          type="boolean"
          stream={this.includeTags}
          label={app.translator.trans('fof-webhooks.admin.modal.include_tags_label')}
          help={app.translator.trans('fof-webhooks.admin.modal.include_tags_help')}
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
    return {
      service: this.service(),
      url: this.url().trim(),
      events: [...this.events()].sort(),
      groupId: Number(this.audience() === 'admins' ? Group.ADMINISTRATOR_ID : Group.GUEST_ID),
      tagId: this.tagIds(),
      includeTags: this.includeTags(),
      name: this.name(),
      extraText: this.extraText(),
      usePlainText: this.usePlainText(),
      maxPostContentLength: Number(this.maxPostContentLength()) || 0,
    };
  }

  /**
   * Only what was changed is sent, so an old value the API no longer accepts doesn't block the rest.
   */
  protected changedData(): Record<string, unknown> {
    const data = this.submitData();

    // Taken on the first draw rather than in `oninit()`, which other extensions add their fields after.
    this.initialData ??= data;

    return Object.fromEntries(Object.entries(data).filter(([key, value]) => JSON.stringify(value) !== JSON.stringify(this.initialData![key])));
  }

  onsubmit(e: SubmitEvent) {
    e.preventDefault();

    // `FormModal` only sees to this from Flarum 2.1.1, and a second one would add the webhook twice.
    if (this.loading) return;

    this.loading = true;
    this.alertAttrs = null;

    this.save().then(() => {
      if (this.isDirty()) return this.loaded();

      this.hide();
      m.redraw();
    }, this.loaded.bind(this));
  }

  protected async save() {
    const options = { errorHandler: this.onerror.bind(this) };
    const data = this.changedData();

    if (this.webhook.exists) {
      await this.webhook.save(data, options);
    } else {
      const { events, ...rest } = data;

      this.webhook = await this.webhook.save({ service: this.service(), ...rest }, options);
      this.attrs.oncreated?.(this.webhook);
      Object.assign(this.initialData!, rest);

      // The API creates every webhook without events.
      if (events) await this.webhook.save({ events }, options);
    }

    Object.assign(this.initialData!, data);
  }
}
