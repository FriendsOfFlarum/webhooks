import app from 'flarum/admin/app';
import Model from 'flarum/common/Model';
import type { ApiResponseSingle } from 'flarum/common/Store';
import type Tag from 'ext:flarum/tags/common/models/Tag';

export default class Webhook extends Model {
  service = Model.attribute<string>('service');
  url = Model.attribute<string>('url');

  error = Model.attribute<string | null>('error');
  events = Model.attribute<string[], string[] | undefined>('events', (events) => events ?? []);

  tagId = Model.attribute<string[], string[] | null>('tagId', (ids) => (ids ?? []).map(String));

  groupId = Model.attribute<string | null, number | string | null>('groupId', (id) => (id === null || id === undefined ? null : String(id)));
  extraText = Model.attribute<string | null>('extraText');
  name = Model.attribute<string | null>('name');

  isValid = Model.attribute<boolean>('isValid', Boolean);

  usePlainText = Model.attribute<boolean>('usePlainText', Boolean);
  maxPostContentLength = Model.attribute<number | null>('maxPostContentLength');

  includeTags = Model.attribute<boolean>('includeTags', Boolean);

  protected lastRequest: Promise<unknown> = Promise.resolve();

  tags(): Tag[] {
    return this.tagId()
      .map((id) => app.store.getById<Tag>('tags', id))
      .filter((tag): tag is Tag => !!tag);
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
