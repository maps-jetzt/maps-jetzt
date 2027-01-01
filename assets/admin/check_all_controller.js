import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['all', 'one', 'count'];

    connect() {
        this.update();
    }

    toggle() {
        this.oneTargets.forEach((box) => { box.checked = this.allTarget.checked; });
        this.update();
    }

    update() {
        const checked = this.oneTargets.filter((box) => box.checked).length;
        this.allTarget.checked = checked === this.oneTargets.length;
        this.allTarget.indeterminate = checked > 0 && !this.allTarget.checked;
        this.countTarget.textContent = checked > 0 ? `${checked} angekreuzt` : '';
    }
}
