/**
 * The services webhooks can be sent to. Extensions can register more, in PHP.
 */
export declare function services(): string[];
export declare function serviceName(service: string): string;
export declare function serviceHelp(service: string): string;
export declare function translated(id: string): string | null;
