import '../css/app.css';

import { createInertiaApp } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import type { DefineComponent } from 'vue';
import { createApp, h } from 'vue';
import { ZiggyVue } from '../../vendor/tightenco/ziggy';
import VersionBanner from './components/VersionBanner.vue';
import { initializeTheme } from './composables/useAppearance';
import { installCsrfHeader } from './lib/csrfHeader';
import { installNativeValidity } from './lib/nativeValidity';
import { installSearchableSelect } from './lib/searchableSelect';
import { installUploadNotice } from './lib/uploadNotice';

// Extra env variables for Vite (import.meta.glob etc. come from vite/client).
declare global {
    interface ImportMetaEnv {
        readonly VITE_APP_NAME: string;
    }
}

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

createInertiaApp({
    title: (title) => `${title} - ${appName}`,
    resolve: (name) => resolvePageComponent(`./pages/${name}.vue`, import.meta.glob<DefineComponent>('./pages/**/*.vue')),
    setup({ el, App, props, plugin }) {
        installCsrfHeader(props.initialPage.props.csrf_token);

        createApp({ render: () => [h(VersionBanner, { loaded: props.initialPage.version }), h(App, props)] })
            .use(plugin)
            .use(ZiggyVue)
            .mount(el);
    },
    progress: {
        color: '#4B5563',
    },
});

// A request over the server's size limit: a Thai message instead of an error window.
installUploadNotice();

// The browser's "Please fill out this field." popups in Thai.
installNativeValidity();

// Every dropdown opens with a search box.
installSearchableSelect();

// This will set light / dark mode on page load...
initializeTheme();
