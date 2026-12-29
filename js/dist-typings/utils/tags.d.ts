import type Mithril from 'mithril';
import type Tag from 'ext:flarum/tags/common/models/Tag';
export declare function isDeleted(id: string): boolean;
/**
 * The tags with these IDs, leaving out ones that aren't loaded or no longer exist.
 */
export declare function findTags(ids: string[]): Tag[];
export declare function tagsKnown(ids: string[]): boolean;
/**
 * Asks for the tags again, as other admins can have added or deleted some: `app.tagList.load()`
 * only does so once. Any of these IDs, or of the tags loaded before, that isn't
 * among them is that of a deleted tag.
 */
export declare function refreshTags(ids: string[]): Promise<void>;
/**
 * Which tags a webhook is restricted to, or only how many when that isn't known.
 */
export declare function tagsText(ids: string[]): Mithril.Children;
