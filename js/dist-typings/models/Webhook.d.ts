import Model from 'flarum/common/Model';
import type { ApiResponseSingle } from 'flarum/common/Store';
import type Tag from 'ext:flarum/tags/common/models/Tag';
export default class Webhook extends Model {
    service: () => string;
    url: () => string;
    error: () => string | null;
    events: () => string[];
    tagId: () => string[];
    groupId: () => string | null;
    extraText: () => string | null;
    name: () => string | null;
    isValid: () => boolean;
    /** Whether the URL is one its service gives out. Messages are sent to others too. */
    hasExpectedUrl: () => boolean;
    usePlainText: () => boolean;
    maxPostContentLength: () => number | null;
    includeTags: () => boolean;
    /** The secret itself is never sent to the browser. */
    hasSecret: () => boolean;
    /** How many saves and deletes haven't been answered yet. */
    pendingRequests: number;
    protected lastRequest: Promise<unknown>;
    tags(): Tag[];
    /**
     * The events it is sent for. It can also have ones of an extension that is disabled now.
     */
    activeEvents(): string[];
    /**
     * Whether it only sends what guests can see. As on the server, that goes for one whose group is
     * gone, and any group other than guests is sent everything.
     */
    isPublic(): boolean;
    save(...args: Parameters<Model['save']>): Promise<ApiResponseSingle<this>>;
    delete(...args: Parameters<Model['delete']>): ReturnType<Model['delete']>;
    /**
     * Sends one request at a time: each response, and the rollback of a failed save, carries
     * every attribute, so an overlapping one would put back values that have since changed.
     */
    protected enqueue<T>(request: () => Promise<T>): Promise<T>;
}
