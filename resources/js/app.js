import './bootstrap';
import 'vue-sonner/style.css';
import '../css/app.css';

import { createApp } from 'vue';
import { createPinia } from 'pinia';
import App from '@/App.vue';
import router from '@/router';
import { startAuthSync } from '@/lib/authSync';
import { initializeColorMode } from '@/lib/colorMode';
import { installModalKeyboard } from '@/lib/modalKeyboard';

// Paint the saved mode before Vue renders so a refresh does not flash the
// light palette before the user's dark preference is applied.
initializeColorMode();

const app = createApp(App);

app.use(createPinia());
app.use(router);

// Every tab shares one session: sign-ins and sign-outs follow across tabs.
startAuthSync(router);

app.mount('#app');

installModalKeyboard();
router.isReady().then(() => {
    const whenIdle = window.requestIdleCallback ?? ((callback) => setTimeout(callback, 1));
    const start = () => setTimeout(
        () => whenIdle(() => window.dispatchEvent(new Event('app:prefetch')), { timeout: 10000 }),
        4000,);
    document.readyState === 'complete' ? start() : window.addEventListener('load', start, { once: true });
});
