import app from 'flarum/admin/app';
import Extend from 'flarum/common/extenders';
import WebhooksPage from './components/WebhooksPage';
import Webhook from './models/Webhook';

export default [
  new Extend.Store().add('fof-webhooks', Webhook),

  new Extend.Admin()
    .page(WebhooksPage)
    .tab(() => ({
      id: 'settings',
      icon: 'fas fa-sliders-h',
      label: app.translator.trans('fof-webhooks.admin.tabs.settings'),
    }))
    .section(() => ({
      id: 'troubleshooting',
      tab: 'settings',
      icon: 'fas fa-bug',
      label: app.translator.trans('fof-webhooks.admin.sections.troubleshooting.label'),
      description: app.translator.trans('fof-webhooks.admin.sections.troubleshooting.description'),
    }))
    .setting(() => ({
      setting: 'fof-webhooks.debug',
      section: 'troubleshooting',
      type: 'boolean',
      label: app.translator.trans('fof-webhooks.admin.settings.debug_label'),
      help: app.translator.trans('fof-webhooks.admin.settings.debug_help'),
    })),
];
