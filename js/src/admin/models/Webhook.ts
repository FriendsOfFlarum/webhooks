import app from 'flarum/admin/app';
import Model from 'flarum/common/Model';
import type { ApiResponseSingle } from 'flarum/common/Store';
import type Tag from 'ext:flarum/tags/common/models/Tag';

type EventChange = { event: string; enabled: boolean };

export default class Webhook extends Model {
  service = Model.attribute<string>('service');
  url = Model.attribute<string>('url');

  error = Model.attribute<string | null>('error');
  events = Model.attribute<string[]>('events');

  tagId = Model.attribute<string[], string[] | null>('tagId', (ids) => ids ?? []);

  groupId = Model.attribute<string | null, number | string | null>('groupId', (id) => (id === null || id === undefined ? null : String(id)));
  extraText = Model.attribute<string | null>('extraText');
  name = Model.attribute<string | null>('name');

  isValid = Model.attribute<boolean>('isValid', Boolean);

  usePlainText = Model.attribute<boolean>('usePlainText', Boolean);
  maxPostContentLength = Model.attribute<number | null>('maxPostContentLength');

  includeTags = Model.attribute<boolean>('includeTags', Boolean);

  protected lastRequest: Promise<unknown> = Promise.resolve();
  protected eventChanges: EventChange[] = [];

  tags(): (Tag | undefined)[] {
    return this.tagId().map((id) => app.store.getById<Tag>('tags', id));
  }

  /**
   * The events switched on, including changes still being saved.
   */
  selectedEvents(): string[] {
    return this.eventChanges.reduce(this.withEventChange.bind(this), this.events());
  }

  isSavingEvent(event: string): boolean {
    return this.eventChanges.some((change) => change.event === event);
  }

  isSavingEvents(): boolean {
    return this.eventChanges.length > 0;
  }

  async toggleEvent(event: string, enabled: boolean, options: Parameters<Model['save']>[1] = {}): Promise<void> {
    const change = { event, enabled };

    this.eventChanges.push(change);

    try {
      // Read once it's this request's turn, so that a change which failed before it isn't sent again.
      await this.enqueue(() => super.save({ events: this.withEventChange(this.events(), change) }, options));
    } finally {
      this.eventChanges = this.eventChanges.filter((other) => other !== change);
    }
  }

  protected withEventChange(events: string[], { event, enabled }: EventChange): string[] {
    const others = events.filter((other) => other !== event);

    return enabled ? [...others, event] : others;
  }

  save(...args: Parameters<Model['save']>): Promise<ApiResponseSingle<this>> {
    return this.enqueue(() => super.save(...args));
  }

  delete(...args: Parameters<Model['delete']>): ReturnType<Model['delete']> {
    return this.enqueue(() => super.delete(...args));
  }

  /**
   * Sends one request at a time: each response, and the rollback of a failed save, carries
   * every attribute, so an overlapping one would put back values that have since changed.
   */
  protected enqueue<T>(request: () => Promise<T>): Promise<T> {
    const result = this.lastRequest.then(request);

    this.lastRequest = result.catch(() => {});

    return result;
  }
}
