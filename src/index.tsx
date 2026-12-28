import './styles.css';
import { definePterodactylExtension } from '@pterodactyl/sdk';
import { useOpen } from './plans';
import { named } from './named';

export default definePterodactylExtension({
    setup({ screens }) {
        // Closed by Plans: no entry in the menu and no page.
        screens.register('main', named(() => import('./Server')), { visible: ({ server }) => useOpen('templates', server) });
        screens.register('people', named(() => import('./People')));
        screens.register('admin', named(() => import('./Admin')));
    },
});
