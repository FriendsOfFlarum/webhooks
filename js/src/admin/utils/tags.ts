import app from 'flarum/admin/app';

import type Tag from 'ext:flarum/tags/common/models/Tag';

/**
 * The tags with these IDs, leaving out ones that aren't loaded or no longer exist.
 */
export function findTags(ids: string[]): Tag[] {
  return ids.map((id) => app.store.getById<Tag>('tags', id)).filter((tag): tag is Tag => !!tag);
}
