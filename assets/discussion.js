import './discussion.scss';
import { init } from './discussion-widget.mjs';

// Entry point. The widget lives in a module of its own without the stylesheet import, so the
// tests can load it in Node.
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
} else {
    init();
}
