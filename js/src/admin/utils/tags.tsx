import type Mithril from 'mithril';

import app from 'flarum/admin/app';

import tagsLabel from 'ext:flarum/tags/common/helpers/tagsLabel';
import type Tag from 'ext:flarum/tags/common/models/Tag';

/**
 * IDs the API was asked about and had no tag for, unlike those of tags that aren't loaded.
 */
const deletedIds = new Set<string>();

export function isDeleted(id: string): boolean {
  return deletedIds.has(id);
}

/**
 * The tags with these IDs, leaving out ones that aren't loaded or no longer exist.
 */
export function findTags(ids: string[]): Tag[] {
  return ids.map((id) => app.store.getById<Tag>('tags', id)).filter((tag): tag is Tag => !!tag && !isDeleted(tag.id()!));
}

export function tagsKnown(ids: string[]): boolean {
  return ids.every((id) => isDeleted(id) || app.store.getById('tags', id));
}

/**
 * Asks for the tags again, as other admins can have added or deleted some: `app.tagList.load()`
 * only does so once. Any of these IDs, or of the tags loaded before, that isn't
 * among them is that of a deleted tag.
 */
export async function refreshTags(ids: string[]): Promise<void> {
  const existing = new Set((await app.tagList.query(['parent'])).map((tag) => tag.id()));

  const loaded = app.store.all<Tag>('tags').map((tag) => tag.id()!);

  [...ids, ...loaded].forEach((id) => (existing.has(id) ? deletedIds.delete(id) : deletedIds.add(id)));
}

/**
 * Which tags a webhook is restricted to, or only how many when that isn't known.
 */
export function tagsText(ids: string[]): Mithril.Children {
  if (!ids.length) return app.translator.trans('fof-webhooks.admin.webhooks.any_tag_text');

  const tags = findTags(ids);

  if (tags.length && tagsKnown(ids)) return tagsLabel(tags);

  return app.translator.trans('fof-webhooks.admin.webhooks.tags_text', { count: ids.length });
}
