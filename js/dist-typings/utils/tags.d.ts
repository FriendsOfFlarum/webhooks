import type Tag from 'ext:flarum/tags/common/models/Tag';
/**
 * The tags with these IDs, leaving out ones that aren't loaded or no longer exist.
 */
export declare function findTags(ids: string[]): Tag[];
