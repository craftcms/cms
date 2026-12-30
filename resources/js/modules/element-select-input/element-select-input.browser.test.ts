/// <reference types="vite-plus/test/browser/providers/playwright" />
import {afterEach, expect, it} from 'vite-plus/test';
import '../../../css/cp.css';
import './base-element-select-input';

afterEach(() => {
  document.documentElement.removeAttribute('dir');
  document.body.innerHTML = '';
});

/** A row as `_elements/structurelist.twig` renders it. */
const row = (level: number, label: string) => {
  const indent = (level - 1) * 35;

  return `<div class="row" style="margin-left: -${indent}px; padding-left: ${indent}px;"><span class="element chip" data-label="${label}" style="display: inline-block">${label}</span></div>`;
};

it.each(['ltr', 'rtl'])(
  'indents each level of a structured selection (%s)',
  (dir) => {
    document.documentElement.dir = dir;
    document.body.innerHTML = `
      <div class="elementselect" style="width: 400px">
        <ul class="elements structure">
          <li>${row(1, 'Parent')}<ul>
            <li>${row(2, 'Child')}<ul>
              <li>${row(3, 'Grandchild')}</li>
            </ul></li>
          </ul></li>
        </ul>
      </div>`;

    const list = document.querySelector('.elements')!.getBoundingClientRect();
    const start = (label: string) => {
      const chip = document
        .querySelector(`[data-label="${label}"]`)!
        .getBoundingClientRect();

      return dir === 'rtl' ? list.right - chip.right : chip.left - list.left;
    };

    expect(start('Parent')).toBe(0);
    expect(start('Child')).toBe(35);
    expect(start('Grandchild')).toBe(70);
  }
);
