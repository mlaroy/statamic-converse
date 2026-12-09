import AssistantPage from './pages/Assistant.vue';
import UsagePage from './pages/Usage.vue';
import ChangeLogPage from './pages/ChangeLog.vue';
import LinkedAccountsPage from './pages/LinkedAccounts.vue';

Statamic.booting(() => {
    Statamic.$inertia.register('statamic-converse::Assistant', AssistantPage);
    Statamic.$inertia.register('statamic-converse::LinkedAccounts', LinkedAccountsPage);
    Statamic.$inertia.register('statamic-converse::ChangeLog', ChangeLogPage);
    Statamic.$inertia.register('statamic-converse::Usage', UsagePage);
});
