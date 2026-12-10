import { createApp } from 'vue';
import Terminal from './Terminal.vue';

const target = document.getElementById('terminal');

if (target) {
    createApp(Terminal, {
        ...target.dataset,
        csrfToken: document.querySelector('meta[name="csrf-token"]').content,
    }).mount(target);
}
