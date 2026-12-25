import './styles.css';
import { definePterodactylExtension } from '@pterodactyl/sdk';
import { useOpen } from './plans';

export default definePterodactylExtension({
    setup({ screens }) {
        // Closed by Plans: no entry in the menu and no page.
        screens.register('main', () => import('./Server'), { visible: ({ server }) => useOpen('templates', server) });
        screens.register('people', () => import('./People'));
        screens.register('admin', () => import('./Admin'));
    },
});
