import app from 'flarum/admin/app';
import Model from 'flarum/common/Model';
import Group from 'flarum/common/models/Group';
import type { ApiResponseSingle } from 'flarum/common/Store';
import type Tag from 'ext:flarum/tags/common/models/Tag';

import { registeredEvents } from '../utils/events';
import { findTags } from '../utils/tags';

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

  /** Whether the URL is one its service gives out. Messages are sent to others too. */
  hasExpectedUrl = Model.attribute<boolean>('hasExpectedUrl', Boolean);

  usePlainText = Model.attribute<boolean>('usePlainText', Boolean);
  maxPostContentLength = Model.attribute<number | null>('maxPostContentLength');

  includeTags = Model.attribute<boolean>('includeTags', Boolean);

  /** The secret itself is never sent to the browser. */
  hasSecret = Model.attribute<boolean>('hasSecret', Boolean);

  /** How many saves and deletes haven't been answered yet. */
  pendingRequests = 0;

  protected lastRequest: Promise<unknown> = Promise.resolve();

  tags(): Tag[] {
    return findTags(this.tagId());
  }

  /**
   * The events it is sent for. It can also have ones of an extension that is disabled now.
   */
  activeEvents(): string[] {
    return this.events().filter((event) => registeredEvents().includes(event));
  }

  /**
   * Whether it only sends what guests can see. As on the server, that goes for one whose group is
   * gone, and any group other than guests is sent everything.
   */
  isPublic(): boolean {
    const id = this.groupId();

    return id === null || id === Group.GUEST_ID || !app.store.getById('groups', id);
  }

  save(...args: Parameters<Model['save']>): Promise<ApiResponseSingle<this>> {
    // The store keeps whatever is saved, answered or not.
    return this.enqueue(() => super.save(...args).finally(() => delete this.data.attributes?.secret));
  }

  delete(...args: Parameters<Model['delete']>): ReturnType<Model['delete']> {
    return this.enqueue(() => super.delete(...args));
  }

  /**
   * Sends one request at a time: each response, and the rollback of a failed save, carries
   * every attribute, so an overlapping one would put back values that have since changed.
   */
  protected enqueue<T>(request: () => Promise<T>): Promise<T> {
    this.pendingRequests++;

    const result = this.lastRequest.then(request).finally(() => this.pendingRequests--);

    this.lastRequest = result.catch(() => {});

    return result;
  }
}
