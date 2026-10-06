import Alpine from 'alpinejs';
import quiz from './quiz';
import admin from './admin';

window.Alpine = Alpine;

Alpine.data('quiz', quiz);
Alpine.data('adminPage', admin);

Alpine.start();
