import AssistantPage from './pages/Assistant.vue';
import LinkedAccountsPage from './pages/LinkedAccounts.vue';

Statamic.booting(() => {
    Statamic.$inertia.register('statamic-converse::Assistant', AssistantPage);
    Statamic.$inertia.register('statamic-converse::LinkedAccounts', LinkedAccountsPage);
});
