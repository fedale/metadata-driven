import { Controller } from '@hotwired/stimulus';

/*
 * A menu of the sections of a page (the account page, an object's admin page): each link points at
 * a section by its id, and the link of the section being read is marked (aria-current, and the
 * current class: data-scroll-spy-current-class, else md-account__nav-item--current).
 * The section being read is the last one whose top has passed a line a third down the window;
 * at the bottom of the page, the last one, however short.
 */
export default class extends Controller {
    static targets = ['link'];
    static classes = ['current'];

    connect() {
        this.sections = this.linkTargets.map((link) => document.getElementById(link.hash.slice(1)));
        this.update = this.update.bind(this);
        this.onScroll = () => {
            if (!this.pending) {
                this.pending = true;
                window.requestAnimationFrame(() => {
                    this.pending = false;
                    this.update();
                });
            }
        };
        window.addEventListener('scroll', this.onScroll, { passive: true });
        window.addEventListener('resize', this.onScroll, { passive: true });
        this.update();
    }

    disconnect() {
        window.removeEventListener('scroll', this.onScroll);
        window.removeEventListener('resize', this.onScroll);
    }

    update() {
        const line = window.innerHeight / 3;
        const atBottom = window.innerHeight + window.scrollY >= document.documentElement.scrollHeight - 2;
        let current = 0;
        this.sections.forEach((section, index) => {
            if (section && section.getBoundingClientRect().top <= line) {
                current = index;
            }
        });
        if (atBottom && window.scrollY > 0) {
            current = this.sections.length - 1;
        }
        this.linkTargets.forEach((link, index) => {
            const isCurrent = index === current;
            link.classList.toggle(this.hasCurrentClass ? this.currentClass : 'md-account__nav-item--current', isCurrent);
            isCurrent ? link.setAttribute('aria-current', 'location') : link.removeAttribute('aria-current');
        });
    }
}
