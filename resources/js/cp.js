import AssistantPage from './pages/Assistant.vue';

Statamic.booting(() => {
    Statamic.$inertia.register('statamic-converse::Assistant', AssistantPage);
});
