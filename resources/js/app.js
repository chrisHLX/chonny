import './bootstrap';

// SortableJS loads only on pages with an x-sortable list (./sortable.js), not with every page.
import sortable from './sortable';
import playstyle from './playstyle';

import { Livewire, Alpine } from '../../vendor/livewire/livewire/dist/livewire.esm';
Alpine.plugin(sortable);
Alpine.plugin(playstyle);
// /sc2/review: the replay reader loads only there.
Alpine.data('sc2Review', options => ({ init() { import('./sc2/page.js').then(({ default: mount }) => mount(this.$el, options)); } }));
Livewire.start();
