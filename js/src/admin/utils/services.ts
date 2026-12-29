import app from 'flarum/admin/app';
import extractText from 'flarum/common/utils/extractText';

const ICONS: Record<string, string> = {
  discord: 'fab fa-discord',
  slack: 'fab fa-slack',
  'microsoft-teams': 'fab fa-microsoft',
};

/**
 * The services webhooks can be sent to. Extensions can register more, in PHP.
 */
export function services(): string[] {
  return app.data['fof-webhooks.services'] as string[];
}

export function serviceName(service: string): string {
  return translated(`fof-webhooks.admin.settings.services.${service}`) ?? service;
}

export function serviceIcon(service: string): string {
  return ICONS[service] ?? 'fas fa-link';
}

export function serviceHelp(service: string): string {
  return (
    translated(`fof-webhooks.admin.settings.service_help.${service}`) ?? extractText(app.translator.trans('fof-webhooks.admin.settings.help.url'))
  );
}

export function translated(id: string): string | null {
  return id in app.translator.translations ? app.translator.trans(id, {}, true) : null;
}
