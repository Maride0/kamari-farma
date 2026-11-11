import './bootstrap';
import './coa-header-select';
import { installNumericWheelGuards } from './numeric-input-safety';

installNumericWheelGuards(document);

import Alpine from 'alpinejs';
import { patientSelector } from './patient-selector';

Alpine.data('patientSelector', patientSelector);

window.Alpine = Alpine;

Alpine.start();
