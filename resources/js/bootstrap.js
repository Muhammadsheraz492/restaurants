import axios from 'axios';
window.axios = axios;

window.axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';

// Echo (the live socket) is created by the screens that use it — see
// ensureEcho() in ./echo — so the login page never opens one.
