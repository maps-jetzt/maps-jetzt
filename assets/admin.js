// Eigener Einstieg statt der Controller aus bootstrap.js: der Adminbereich braucht keine Karte,
// und die öffentlichen Seiten laden nichts vom Adminbereich.
import 'bootstrap/dist/css/bootstrap.min.css';
import './styles/admin.css';

import 'bootstrap';
import { Application } from '@hotwired/stimulus';
import CheckAllController from './admin/check_all_controller.js';
import ConfirmController from './admin/confirm_controller.js';
import PasskeyController from './admin/passkey_controller.js';

const app = Application.start();
app.register('check-all', CheckAllController);
app.register('confirm', ConfirmController);
app.register('passkey', PasskeyController);
