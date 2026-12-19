import './bootstrap';

import Alpine from 'alpinejs';

window.Alpine = Alpine;
Alpine.start();

// Core
import './core/bus';
import {
    bindSarionosStaticTreeExplorer,
} from '../../../../packages/sarionos-ui/resources/js/tree-explorer';

import {
    initSarionosDocumentationLibrary,
} from '../../../../packages/sarionos-ui/resources/js/components/documentation/library';

import {
    initSarionosFolderManagement,
} from '../../../../packages/sarionos-ui/resources/js/components/folders/management';

const initDocumentationExplorer = () => {
    initSarionosDocumentationLibrary();
    initSarionosFolderManagement();

    document.querySelectorAll(
        '[data-so-documentation-library] [data-so-tree-explorer]'
    ).forEach((tree) => {
        bindSarionosStaticTreeExplorer(tree);
    });
};

if (document.readyState === 'loading') {
    document.addEventListener(
        'DOMContentLoaded',
        initDocumentationExplorer,
        { once: true }
    );
} else {
    initDocumentationExplorer();
}
