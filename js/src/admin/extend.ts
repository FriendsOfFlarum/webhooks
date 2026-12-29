import app from 'flarum/admin/app';
import Extend from 'flarum/common/extenders';
import WebhooksPage from './components/WebhooksPage';
import Webhook from './models/Webhook';

export default [
  new Extend.Store().add('fof-webhooks', Webhook),

  new Extend.Admin().page(WebhooksPage).setting(() => ({
    setting: 'fof-webhooks.debug',
    type: 'boolean',
    label: app.translator.trans('fof-webhooks.admin.settings.debug_label'),
    help: app.translator.trans('fof-webhooks.admin.settings.debug_help'),
  })),
];
