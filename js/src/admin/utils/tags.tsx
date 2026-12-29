import type Mithril from 'mithril';

import app from 'flarum/admin/app';

import tagsLabel from 'ext:flarum/tags/common/helpers/tagsLabel';
import type Tag from 'ext:flarum/tags/common/models/Tag';

const deletedIds = new Set<string>();

/**
 * The tags with these IDs, leaving out ones that aren't loaded or no longer exist.
 */
export function findTags(ids: string[]): Tag[] {
  return ids.map((id) => app.store.getById<Tag>('tags', id)).filter((tag): tag is Tag => !!tag);
}

/**
 * The IDs of tags known to have been deleted, rather than just not loaded.
 */
export function deletedTags(ids: string[]): string[] {
  return ids.filter((id) => deletedIds.has(id) && !app.store.getById('tags', id));
}

/**
 * Whether each of these IDs is either loaded or known to have been deleted.
 */
export function tagsKnown(ids: string[]): boolean {
  return findTags(ids).length + deletedTags(ids).length === ids.length;
}

/**
 * Asks for the tags again, as other admins can have added or deleted some: `app.tagList.load()`
 * only does so once. Any of these IDs that isn't among them is that of a deleted tag.
 */
export async function refreshTags(ids: string[]): Promise<void> {
  const tags = await app.tagList.query(['parent']);

  app.store
    .all<Tag>('tags')
    .filter((tag) => !tags.includes(tag))
    .forEach((tag) => app.store.remove(tag));

  ids.filter((id) => !app.store.getById('tags', id)).forEach((id) => deletedIds.add(id));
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
