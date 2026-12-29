import app from 'flarum/admin/app';

/**
 * The events webhooks can be sent for, by PHP class. Extensions can register more, in PHP.
 */
export function registeredEvents(): string[] {
  return app.data['fof-webhooks.events'] as string[];
}
