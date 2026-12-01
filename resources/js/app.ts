import '../sass/app.scss';
import 'bootstrap-vue-next/dist/bootstrap-vue-next.css';
import { createApp } from 'vue';
import { createBootstrap } from 'bootstrap-vue-next';
import App from './App.vue';
import { setMessages } from './lib/i18n';
import { initTheme } from './lib/theme';
import type { BootData } from './lib/types';

const bootElement = document.getElementById('boot');
if (bootElement?.textContent) {
  const boot = JSON.parse(bootElement.textContent) as BootData;
  setMessages(boot.messages);
  createApp(App, { boot }).use(createBootstrap()).mount('#app');
  initTheme();
}
