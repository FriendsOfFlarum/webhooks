import type Mithril from 'mithril';

import app from 'flarum/admin/app';
import Button from 'flarum/common/components/Button';
import Dropdown from 'flarum/common/components/Dropdown';
import FieldSet from 'flarum/common/components/FieldSet';
import Form from 'flarum/common/components/Form';
import FormGroup from 'flarum/common/components/FormGroup';
import FormModal, { type IFormModalAttrs } from 'flarum/common/components/FormModal';
import Icon from 'flarum/common/components/Icon';
import Switch from 'flarum/common/components/Switch';
import Group from 'flarum/common/models/Group';
import extractText from 'flarum/common/utils/extractText';
import generateElementId from 'flarum/common/utils/generateElementId';
import ItemList from 'flarum/common/utils/ItemList';
import Stream from 'flarum/common/utils/Stream';

import type Webhook from '../models/Webhook';

export const GROUP_ICONS: Record<string, string> = {
  [Group.GUEST_ID]: 'fas fa-globe',
  [Group.MEMBER_ID]: 'fas fa-user',
};

export interface WebhookEvent {
  /** The event's PHP class. */
  className: string;
  name: string;
}

export interface WebhookEditModalAttrs extends IFormModalAttrs {
  webhook: Webhook;
}

export default class WebhookEditModal extends FormModal<WebhookEditModalAttrs> {
  webhook!: Webhook;

  groupId!: Stream<string>;
  extraText!: Stream<string>;
  name!: Stream<string>;
  usePlainText!: Stream<boolean>;
  maxPostContentLength!: Stream<string | number>;
  includeTags!: Stream<boolean>;

  /** The events switched on, including changes still being saved. */
  events!: string[];
  savingEvents: string[] = [];

  protected initialData?: Record<string, unknown>;

  protected readonly groupButtonId = generateElementId();
  protected readonly groupHelpId = generateElementId();

  oninit(vnode: Mithril.Vnode<WebhookEditModalAttrs, this>) {
    super.oninit(vnode);

    this.webhook = this.attrs.webhook;

    this.groupId = Stream(this.webhook.groupId() ?? Group.GUEST_ID);
    this.extraText = Stream(this.webhook.extraText() ?? '');
    this.name = Stream(this.webhook.name() ?? '');
    this.usePlainText = Stream(this.webhook.usePlainText());
    this.maxPostContentLength = Stream<string | number>(this.webhook.maxPostContentLength() ?? '');
    this.includeTags = Stream(this.webhook.includeTags());

    this.events = this.webhook.events();
  }

  className() {
    return 'Modal--medium';
  }

  title() {
    return app.translator.trans('fof-webhooks.admin.settings.modal.title');
  }

  content() {
    return (
      <div className="FofWebhooksModal Modal-body">
        <Form>{this.fields().toArray()}</Form>
      </div>
    );
  }

  /**
   * The form's fields. One added here is saved once its value is in `submitData()`.
   */
  fields(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'usePlainText',
      <FormGroup
        type="boolean"
        stream={this.usePlainText}
        label={app.translator.trans('fof-webhooks.admin.settings.modal.use_plain_text_label')}
        inputAttrs={{ name: 'usePlainText' }}
      />,
      70
    );

    items.add(
      'maxPostContentLength',
      <FormGroup
        type="number"
        min="0"
        name="maxPostContentLength"
        stream={this.maxPostContentLength}
        label={app.translator.trans('fof-webhooks.admin.settings.modal.max_post_content_length_label')}
        help={app.translator.trans('fof-webhooks.admin.settings.modal.max_post_content_length_help')}
      />,
      60
    );

    items.add(
      'extraText',
      <FormGroup
        type="text"
        name="extraText"
        stream={this.extraText}
        label={app.translator.trans('fof-webhooks.admin.settings.modal.extra_text_label')}
        help={app.translator.trans('fof-webhooks.admin.settings.modal.extra_text_help')}
      />,
      50
    );

    items.add(
      'name',
      <FormGroup
        type="text"
        name="name"
        stream={this.name}
        placeholder={app.forum.attribute('title')}
        label={app.translator.trans('fof-webhooks.admin.settings.modal.name_label')}
        help={app.translator.trans('fof-webhooks.admin.settings.modal.name_help')}
      />,
      40
    );

    items.add('group', this.groupField(), 30);

    items.add(
      'events',
      <FieldSet
        className="Webhook-events"
        label={extractText(app.translator.trans('fof-webhooks.admin.settings.modal.events_label'))}
        description={extractText(app.translator.trans('fof-webhooks.admin.settings.modal.description'))}
      >
        {this.eventsItems().toArray()}
      </FieldSet>,
      20
    );

    items.add(
      'submit',
      <div className="Form-group">
        <Button type="submit" className="Button Button--primary" loading={this.loading} disabled={!this.isDirty()}>
          {app.translator.trans('core.admin.settings.submit_button')}
        </Button>
      </div>,
      -10
    );

    return items;
  }

  groupField(): Mithril.Children {
    const group = this.group();
    const label = app.translator.trans('fof-webhooks.admin.settings.modal.group_label');

    return (
      <div className="Form-group">
        <label for={this.groupButtonId}>{label}</label>
        <div id={this.groupHelpId} className="helpText">
          {app.translator.trans('fof-webhooks.admin.settings.modal.group_help')}
        </div>

        <Dropdown
          label={[<Icon name={this.groupIcon(group)} />, group.namePlural()]}
          accessibleToggleLabel={extractText(label)}
          buttonClassName="Button Button--danger"
          buttonAttrs={{ id: this.groupButtonId, name: 'groupId', 'aria-describedby': this.groupHelpId }}
        >
          {this.groupOptions().toArray()}
        </Dropdown>
      </div>
    );
  }

  groupOptions(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    const selected = this.group().id();

    [Group.ADMINISTRATOR_ID, Group.GUEST_ID].forEach((id) => {
      const group = app.store.getById<Group>('groups', id);

      if (!group) return;

      items.add(
        id,
        <Button active={selected === id} disabled={selected === id} icon={this.groupIcon(group)} onclick={() => this.groupId(id)}>
          {group.namePlural()}
        </Button>
      );
    });

    return items;
  }

  /**
   * The chosen group. Webhooks whose group no longer exists are sent what guests can see.
   */
  protected group(): Group {
    return app.store.getById<Group>('groups', this.groupId()) ?? app.store.getById<Group>('groups', Group.GUEST_ID)!;
  }

  protected groupIcon(group: Group): string {
    return group.icon() || GROUP_ICONS[group.id()!];
  }

  eventsItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    if (this.webhook.service() !== 'microsoft-teams') {
      items.add(
        'includeTags',
        <Switch state={this.includeTags()} onchange={this.includeTags} disabled={!this.webhook.tagId().length} inputAttrs={{ name: 'includeTags' }}>
          {app.translator.trans('fof-webhooks.admin.settings.modal.include_matching_tags_label')}
        </Switch>,
        20
      );
    }

    items.add('groups', <div className="Webhook-eventGroups">{this.eventGroupItems().toArray()}</div>, 10);

    return items;
  }

  eventGroupItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    const groups = this.groupEvents();

    Object.keys(groups)
      .sort()
      .forEach((group) => items.add(group, this.eventGroup(group, groups[group])));

    return items;
  }

  /**
   * The available events by where they come from, e.g. `flarum.discussion`.
   */
  groupEvents(): Record<string, WebhookEvent[]> {
    const groups: Record<string, WebhookEvent[]> = {};

    (app.data['fof-webhooks.events'] as string[]).forEach((className) => {
      const match = /^(.+?)\\Events?\\([a-z]+)$/i.exec(className);
      const group = match ? match[1].toLowerCase().replace(/\\/g, '.') : 'other';

      (groups[group] ??= []).push({ className, name: match?.[2] ?? className });
    });

    return groups;
  }

  eventGroup(group: string, events: WebhookEvent[]): Mithril.Children {
    const title = this.translate(group, 'title', group);

    return (
      <div className="Webhook-eventGroup" role="group" aria-label={title}>
        <h3>{title}</h3>
        {events.map(({ className, name }) => (
          <Switch
            state={this.events.includes(className)}
            loading={this.savingEvents.includes(className)}
            onchange={(enabled: boolean) => this.toggleEvent(className, enabled)}
          >
            {this.translate(group, name.toLowerCase(), name)}
          </Switch>
        ))}
      </div>
    );
  }

  /**
   * Extensions can register events we have no translation for.
   */
  protected translate(group: string, key: string, fallback: string): string {
    const id = `fof-webhooks.admin.settings.actions.${group}.${key}`;

    return id in app.translator.translations ? app.translator.trans(id, {}, true) : fallback;
  }

  isDirty(): boolean {
    return Object.keys(this.changedData()).length > 0;
  }

  /**
   * The value of every field, by API attribute.
   */
  submitData(): Record<string, unknown> {
    return {
      extraText: this.extraText(),
      groupId: Number(this.groupId()),
      usePlainText: this.usePlainText(),
      includeTags: this.includeTags(),
      maxPostContentLength: Number(this.maxPostContentLength()) || 0,
      name: this.name(),
    };
  }

  /**
   * Only what was changed is sent, so an old value the API no longer accepts doesn't block the rest.
   */
  protected changedData(): Record<string, unknown> {
    const data = this.submitData();

    // Taken on the first draw rather than in `oninit()`, which other extensions add their fields after.
    this.initialData ??= data;

    return Object.fromEntries(Object.entries(data).filter(([key, value]) => value !== this.initialData![key]));
  }

  onsubmit(e: SubmitEvent) {
    e.preventDefault();

    this.loading = true;

    this.webhook
      .save(this.changedData(), { errorHandler: this.onerror.bind(this) })
      .then(() => {
        this.hide();
        m.redraw();
      })
      .catch(() => {
        this.loading = false;
        m.redraw();
      });
  }

  async toggleEvent(className: string, enabled: boolean) {
    this.events = enabled ? [...this.events, className] : this.events.filter((event) => event !== className);
    this.savingEvents.push(className);

    try {
      await this.webhook.save({ events: this.events }, { errorHandler: this.onerror.bind(this) });
    } catch {
      // Shown by `onerror()`.
    }

    this.savingEvents.splice(this.savingEvents.indexOf(className), 1);

    // Later changes were made on top of this one and are still on their way.
    if (!this.savingEvents.length) this.events = this.webhook.events();

    m.redraw();
  }
}
