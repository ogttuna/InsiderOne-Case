import { createRouter, createWebHistory } from 'vue-router';
import HomePage from '@/pages/HomePage.vue';

// Screens with their own URL, so a saved campaign survives a reload and can be opened in a second tab (Ö-20).
export const router = createRouter({
    history: createWebHistory(),
    scrollBehavior: () => ({ top: 0 }),
    routes: [
        { path: '/', name: 'home', component: HomePage },
        { path: '/campaigns', name: 'campaigns', component: () => import('@/pages/CampaignsPage.vue') },
        {
            path: '/campaigns/:id(\\d+)',
            name: 'campaign',
            component: () => import('@/pages/CampaignPage.vue'),
            props: (route) => ({ id: Number(route.params.id) }),
        },
        {
            path: '/campaigns/:id(\\d+)/delivery',
            name: 'delivery',
            component: () => import('@/pages/DeliveryPage.vue'),
            props: (route) => ({ id: Number(route.params.id) }),
        },
        {
            path: '/system',
            name: 'system',
            component: () => import('@/pages/SystemPage.vue'),
        },
        { path: '/:pathMatch(.*)*', redirect: '/' },
    ],
});
