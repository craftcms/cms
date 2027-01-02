import{n as e,o as t}from"./translate.ts-Bwy_d8K7.js";import{t as n}from"./decorate-B3KLIx2E-B3KLIx2E.js";import{a as r,c as i,d as a,f as o,i as s,n as c,o as l,r as u,t as d}from"./decorators-DxurTT8g.js";import{n as f,t as p}from"./query-Df4-SAIv.js";import{a as m,i as h,t as g}from"./external-links.ts-v_fNN0M1.js";import{a as _,i as v,n as y,o as b,r as x}from"./Config.ts-CMTyoefP.js";import{r as S}from"./actionClient-DlCWcHgA-D2DBT7F1.js";import{n as C,r as w}from"./confirm-dialog.ts-CdruZnu4.js";import{i as T,n as E}from"./focus-return.ts-Cbez7E7Q.js";function D(e){return(t,n)=>{let{slot:r,selector:i}=e??{},a=`slot`+(r?`[name=${r}]`:`:not([name])`);return f(t,n,{get(){let t=(this.renderRoot?.querySelector(a))?.assignedElements(e)??[];return i===void 0?t:t.filter(e=>e.matches(i))}})}}var O={Idle:`idle`,Loading:`loading`,Success:`success`,Error:`error`},k=a`
  .a11y-error {
    position: relative;
    outline: 2px solid var(--c-color-danger-border-normal) !important;
    background-color: rgba(255, 0, 0, 0.1) !important;

    &:after {
      content: '!';
      position: absolute;
      display: inline-flex;
      font-size: calc(11rem / 16);
      padding-block: 0.125em 0.25em;
      padding-inline: 0.5em;
      inset-block-start: -2px;
      inset-inline-start: 0;
      background: var(--c-color-danger-bg-emphasis);
      color: white;
      transform: translateX(-100%);
    }
  }
`,ee=e=>{class t extends e{constructor(...e){super(...e),this.shortcut=null}get shortcutKeys(){let e=this.shortcut;if(typeof e==`string`&&e.trim().startsWith(`{`))try{e=JSON.parse(e)}catch{}return e?typeof e==`string`?{key:e,alt:!1,shift:!1}:{key:e.key,alt:e.alt??!1,shift:e.shift??!1}:null}get shortcutAriaKeys(){let e=this.shortcutKeys;return e?[/mac|iphone|ipad|ipod/i.test(navigator.platform)?`Meta`:`Control`,...e.alt?[`Alt`]:[],...e.shift?[`Shift`]:[],e.key.length===1?e.key.toUpperCase():e.key].join(`+`):null}}return n([c()],t.prototype,`shortcut`,void 0),t},A=a`
  :host {
    box-sizing: border-box;
  }

  :host *,
  :host *::before,
  :host *::after {
    box-sizing: inherit;
  }

  [hidden] {
    display: none !important;
  }
`;a`
  :host([data-color='red']),
  [data-color='red'] {
    --c-color-fill-quiet: var(--c-color-red-fill-quiet);
    --c-color-border-quiet: var(--c-color-red-border-quiet);
    --c-color-on-quiet: var(--c-color-red-on-quiet);
    --c-color-fill-normal: var(--c-color-red-fill-normal);
    --c-color-border-normal: var(--c-color-red-border-normal);
    --c-color-on-normal: var(--c-color-red-on-normal);
    --c-color-fill-loud: var(--c-color-red-fill-loud);
    --c-color-border-loud: var(--c-color-red-border-loud);
    --c-color-on-loud: var(--c-color-red-on-loud);
  }

  :host([data-color='orange']),
  [data-color='orange'] {
    --c-color-fill-quiet: var(--c-color-orange-fill-quiet);
    --c-color-border-quiet: var(--c-color-orange-border-quiet);
    --c-color-on-quiet: var(--c-color-orange-on-quiet);
    --c-color-fill-normal: var(--c-color-orange-fill-normal);
    --c-color-border-normal: var(--c-color-orange-border-normal);
    --c-color-on-normal: var(--c-color-orange-on-normal);
    --c-color-fill-loud: var(--c-color-orange-fill-loud);
    --c-color-border-loud: var(--c-color-orange-border-loud);
    --c-color-on-loud: var(--c-color-orange-on-loud);
  }

  :host([data-color='amber']),
  [data-color='amber'] {
    --c-color-fill-quiet: var(--c-color-amber-fill-quiet);
    --c-color-border-quiet: var(--c-color-amber-border-quiet);
    --c-color-on-quiet: var(--c-color-amber-on-quiet);
    --c-color-fill-normal: var(--c-color-amber-fill-normal);
    --c-color-border-normal: var(--c-color-amber-border-normal);
    --c-color-on-normal: var(--c-color-amber-on-normal);
    --c-color-fill-loud: var(--c-color-amber-fill-loud);
    --c-color-border-loud: var(--c-color-amber-border-loud);
    --c-color-on-loud: var(--c-color-amber-on-loud);
  }

  :host([data-color='yellow']),
  [data-color='yellow'] {
    --c-color-fill-quiet: var(--c-color-yellow-fill-quiet);
    --c-color-border-quiet: var(--c-color-yellow-border-quiet);
    --c-color-on-quiet: var(--c-color-yellow-on-quiet);
    --c-color-fill-normal: var(--c-color-yellow-fill-normal);
    --c-color-border-normal: var(--c-color-yellow-border-normal);
    --c-color-on-normal: var(--c-color-yellow-on-normal);
    --c-color-fill-loud: var(--c-color-yellow-fill-loud);
    --c-color-border-loud: var(--c-color-yellow-border-loud);
    --c-color-on-loud: var(--c-color-yellow-on-loud);
  }

  :host([data-color='lime']),
  [data-color='lime'] {
    --c-color-fill-quiet: var(--c-color-lime-fill-quiet);
    --c-color-border-quiet: var(--c-color-lime-border-quiet);
    --c-color-on-quiet: var(--c-color-lime-on-quiet);
    --c-color-fill-normal: var(--c-color-lime-fill-normal);
    --c-color-border-normal: var(--c-color-lime-border-normal);
    --c-color-on-normal: var(--c-color-lime-on-normal);
    --c-color-fill-loud: var(--c-color-lime-fill-loud);
    --c-color-border-loud: var(--c-color-lime-border-loud);
    --c-color-on-loud: var(--c-color-lime-on-loud);
  }

  :host([data-color='green']),
  [data-color='green'] {
    --c-color-fill-quiet: var(--c-color-green-fill-quiet);
    --c-color-border-quiet: var(--c-color-green-border-quiet);
    --c-color-on-quiet: var(--c-color-green-on-quiet);
    --c-color-fill-normal: var(--c-color-green-fill-normal);
    --c-color-border-normal: var(--c-color-green-border-normal);
    --c-color-on-normal: var(--c-color-green-on-normal);
    --c-color-fill-loud: var(--c-color-green-fill-loud);
    --c-color-border-loud: var(--c-color-green-border-loud);
    --c-color-on-loud: var(--c-color-green-on-loud);
  }

  :host([data-color='emerald']),
  [data-color='emerald'] {
    --c-color-fill-quiet: var(--c-color-emerald-fill-quiet);
    --c-color-border-quiet: var(--c-color-emerald-border-quiet);
    --c-color-on-quiet: var(--c-color-emerald-on-quiet);
    --c-color-fill-normal: var(--c-color-emerald-fill-normal);
    --c-color-border-normal: var(--c-color-emerald-border-normal);
    --c-color-on-normal: var(--c-color-emerald-on-normal);
    --c-color-fill-loud: var(--c-color-emerald-fill-loud);
    --c-color-border-loud: var(--c-color-emerald-border-loud);
    --c-color-on-loud: var(--c-color-emerald-on-loud);
  }

  :host([data-color='teal']),
  [data-color='teal'] {
    --c-color-fill-quiet: var(--c-color-teal-fill-quiet);
    --c-color-border-quiet: var(--c-color-teal-border-quiet);
    --c-color-on-quiet: var(--c-color-teal-on-quiet);
    --c-color-fill-normal: var(--c-color-teal-fill-normal);
    --c-color-border-normal: var(--c-color-teal-border-normal);
    --c-color-on-normal: var(--c-color-teal-on-normal);
    --c-color-fill-loud: var(--c-color-teal-fill-loud);
    --c-color-border-loud: var(--c-color-teal-border-loud);
    --c-color-on-loud: var(--c-color-teal-on-loud);
  }

  :host([data-color='cyan']),
  [data-color='cyan'] {
    --c-color-fill-quiet: var(--c-color-cyan-fill-quiet);
    --c-color-border-quiet: var(--c-color-cyan-border-quiet);
    --c-color-on-quiet: var(--c-color-cyan-on-quiet);
    --c-color-fill-normal: var(--c-color-cyan-fill-normal);
    --c-color-border-normal: var(--c-color-cyan-border-normal);
    --c-color-on-normal: var(--c-color-cyan-on-normal);
    --c-color-fill-loud: var(--c-color-cyan-fill-loud);
    --c-color-border-loud: var(--c-color-cyan-border-loud);
    --c-color-on-loud: var(--c-color-cyan-on-loud);
  }

  :host([data-color='sky']),
  [data-color='sky'] {
    --c-color-fill-quiet: var(--c-color-sky-fill-quiet);
    --c-color-border-quiet: var(--c-color-sky-border-quiet);
    --c-color-on-quiet: var(--c-color-sky-on-quiet);
    --c-color-fill-normal: var(--c-color-sky-fill-normal);
    --c-color-border-normal: var(--c-color-sky-border-normal);
    --c-color-on-normal: var(--c-color-sky-on-normal);
    --c-color-fill-loud: var(--c-color-sky-fill-loud);
    --c-color-border-loud: var(--c-color-sky-border-loud);
    --c-color-on-loud: var(--c-color-sky-on-loud);
  }

  :host([data-color='blue']),
  [data-color='blue'] {
    --c-color-fill-quiet: var(--c-color-blue-fill-quiet);
    --c-color-border-quiet: var(--c-color-blue-border-quiet);
    --c-color-on-quiet: var(--c-color-blue-on-quiet);
    --c-color-fill-normal: var(--c-color-blue-fill-normal);
    --c-color-border-normal: var(--c-color-blue-border-normal);
    --c-color-on-normal: var(--c-color-blue-on-normal);
    --c-color-fill-loud: var(--c-color-blue-fill-loud);
    --c-color-border-loud: var(--c-color-blue-border-loud);
    --c-color-on-loud: var(--c-color-blue-on-loud);
  }

  :host([data-color='indigo']),
  [data-color='indigo'] {
    --c-color-fill-quiet: var(--c-color-indigo-fill-quiet);
    --c-color-border-quiet: var(--c-color-indigo-border-quiet);
    --c-color-on-quiet: var(--c-color-indigo-on-quiet);
    --c-color-fill-normal: var(--c-color-indigo-fill-normal);
    --c-color-border-normal: var(--c-color-indigo-border-normal);
    --c-color-on-normal: var(--c-color-indigo-on-normal);
    --c-color-fill-loud: var(--c-color-indigo-fill-loud);
    --c-color-border-loud: var(--c-color-indigo-border-loud);
    --c-color-on-loud: var(--c-color-indigo-on-loud);
  }

  :host([data-color='violet']),
  [data-color='violet'] {
    --c-color-fill-quiet: var(--c-color-violet-fill-quiet);
    --c-color-border-quiet: var(--c-color-violet-border-quiet);
    --c-color-on-quiet: var(--c-color-violet-on-quiet);
    --c-color-fill-normal: var(--c-color-violet-fill-normal);
    --c-color-border-normal: var(--c-color-violet-border-normal);
    --c-color-on-normal: var(--c-color-violet-on-normal);
    --c-color-fill-loud: var(--c-color-violet-fill-loud);
    --c-color-border-loud: var(--c-color-violet-border-loud);
    --c-color-on-loud: var(--c-color-violet-on-loud);
  }

  :host([data-color='purple']),
  [data-color='purple'] {
    --c-color-fill-quiet: var(--c-color-purple-fill-quiet);
    --c-color-border-quiet: var(--c-color-purple-border-quiet);
    --c-color-on-quiet: var(--c-color-purple-on-quiet);
    --c-color-fill-normal: var(--c-color-purple-fill-normal);
    --c-color-border-normal: var(--c-color-purple-border-normal);
    --c-color-on-normal: var(--c-color-purple-on-normal);
    --c-color-fill-loud: var(--c-color-purple-fill-loud);
    --c-color-border-loud: var(--c-color-purple-border-loud);
    --c-color-on-loud: var(--c-color-purple-on-loud);
  }

  :host([data-color='fuchsia']),
  [data-color='fuchsia'] {
    --c-color-fill-quiet: var(--c-color-fuchsia-fill-quiet);
    --c-color-border-quiet: var(--c-color-fuchsia-border-quiet);
    --c-color-on-quiet: var(--c-color-fuchsia-on-quiet);
    --c-color-fill-normal: var(--c-color-fuchsia-fill-normal);
    --c-color-border-normal: var(--c-color-fuchsia-border-normal);
    --c-color-on-normal: var(--c-color-fuchsia-on-normal);
    --c-color-fill-loud: var(--c-color-fuchsia-fill-loud);
    --c-color-border-loud: var(--c-color-fuchsia-border-loud);
    --c-color-on-loud: var(--c-color-fuchsia-on-loud);
  }

  :host([data-color='pink']),
  [data-color='pink'] {
    --c-color-fill-quiet: var(--c-color-pink-fill-quiet);
    --c-color-border-quiet: var(--c-color-pink-border-quiet);
    --c-color-on-quiet: var(--c-color-pink-on-quiet);
    --c-color-fill-normal: var(--c-color-pink-fill-normal);
    --c-color-border-normal: var(--c-color-pink-border-normal);
    --c-color-on-normal: var(--c-color-pink-on-normal);
    --c-color-fill-loud: var(--c-color-pink-fill-loud);
    --c-color-border-loud: var(--c-color-pink-border-loud);
    --c-color-on-loud: var(--c-color-pink-on-loud);
  }

  :host([data-color='rose']),
  [data-color='rose'] {
    --c-color-fill-quiet: var(--c-color-rose-fill-quiet);
    --c-color-border-quiet: var(--c-color-rose-border-quiet);
    --c-color-on-quiet: var(--c-color-rose-on-quiet);
    --c-color-fill-normal: var(--c-color-rose-fill-normal);
    --c-color-border-normal: var(--c-color-rose-border-normal);
    --c-color-on-normal: var(--c-color-rose-on-normal);
    --c-color-fill-loud: var(--c-color-rose-fill-loud);
    --c-color-border-loud: var(--c-color-rose-border-loud);
    --c-color-on-loud: var(--c-color-rose-on-loud);
  }

  :host([data-color='white']),
  [data-color='white'] {
    --c-color-fill-quiet: var(--c-color-white-fill-quiet);
    --c-color-border-quiet: var(--c-color-white-border-quiet);
    --c-color-on-quiet: var(--c-color-white-on-quiet);
    --c-color-fill-normal: var(--c-color-white-fill-normal);
    --c-color-border-normal: var(--c-color-white-border-normal);
    --c-color-on-normal: var(--c-color-white-on-normal);
    --c-color-fill-loud: var(--c-color-white-fill-loud);
    --c-color-border-loud: var(--c-color-white-border-loud);
    --c-color-on-loud: var(--c-color-white-on-loud);
  }

  :host([data-color='gray']),
  [data-color='gray'] {
    --c-color-fill-quiet: var(--c-color-gray-fill-quiet);
    --c-color-border-quiet: var(--c-color-gray-border-quiet);
    --c-color-on-quiet: var(--c-color-gray-on-quiet);
    --c-color-fill-normal: var(--c-color-gray-fill-normal);
    --c-color-border-normal: var(--c-color-gray-border-normal);
    --c-color-on-normal: var(--c-color-gray-on-normal);
    --c-color-fill-loud: var(--c-color-gray-fill-loud);
    --c-color-border-loud: var(--c-color-gray-border-loud);
    --c-color-on-loud: var(--c-color-gray-on-loud);
  }

  :host([data-color='black']),
  [data-color='black'] {
    --c-color-fill-quiet: var(--c-color-black-fill-quiet);
    --c-color-border-quiet: var(--c-color-black-border-quiet);
    --c-color-on-quiet: var(--c-color-black-on-quiet);
    --c-color-fill-normal: var(--c-color-black-fill-normal);
    --c-color-border-normal: var(--c-color-black-border-normal);
    --c-color-on-normal: var(--c-color-black-on-normal);
    --c-color-fill-loud: var(--c-color-black-fill-loud);
    --c-color-border-loud: var(--c-color-black-border-loud);
    --c-color-on-loud: var(--c-color-black-on-loud);
  }

  :host([data-color='slate']),
  [data-color='slate'] {
    --c-color-fill-quiet: var(--c-color-slate-fill-quiet);
    --c-color-border-quiet: var(--c-color-slate-border-quiet);
    --c-color-on-quiet: var(--c-color-slate-on-quiet);
    --c-color-fill-normal: var(--c-color-slate-fill-normal);
    --c-color-border-normal: var(--c-color-slate-border-normal);
    --c-color-on-normal: var(--c-color-slate-on-normal);
    --c-color-fill-loud: var(--c-color-slate-fill-loud);
    --c-color-border-loud: var(--c-color-slate-border-loud);
    --c-color-on-loud: var(--c-color-slate-on-loud);
  }

  :host([data-color='neutral']),
  [data-color='neutral'] {
    --c-color-fill-quiet: var(--c-color-neutral-fill-quiet);
    --c-color-border-quiet: var(--c-color-neutral-border-quiet);
    --c-color-on-quiet: var(--c-color-neutral-on-quiet);
    --c-color-fill-normal: var(--c-color-neutral-fill-normal);
    --c-color-border-normal: var(--c-color-neutral-border-normal);
    --c-color-on-normal: var(--c-color-neutral-on-normal);
    --c-color-fill-loud: var(--c-color-neutral-fill-loud);
    --c-color-border-loud: var(--c-color-neutral-border-loud);
    --c-color-on-loud: var(--c-color-neutral-on-loud);
  }

  :host([data-color='accent']),
  [data-color='accent'] {
    --c-color-fill-quiet: var(--c-color-accent-fill-quiet);
    --c-color-border-quiet: var(--c-color-accent-border-quiet);
    --c-color-on-quiet: var(--c-color-accent-on-quiet);
    --c-color-fill-normal: var(--c-color-accent-fill-normal);
    --c-color-border-normal: var(--c-color-accent-border-normal);
    --c-color-on-normal: var(--c-color-accent-on-normal);
    --c-color-fill-loud: var(--c-color-accent-fill-loud);
    --c-color-border-loud: var(--c-color-accent-border-loud);
    --c-color-on-loud: var(--c-color-accent-on-loud);
  }

  :host([data-color='info']),
  [data-color='info'] {
    --c-color-fill-quiet: var(--c-color-info-fill-quiet);
    --c-color-border-quiet: var(--c-color-info-border-quiet);
    --c-color-on-quiet: var(--c-color-info-on-quiet);
    --c-color-fill-normal: var(--c-color-info-fill-normal);
    --c-color-border-normal: var(--c-color-info-border-normal);
    --c-color-on-normal: var(--c-color-info-on-normal);
    --c-color-fill-loud: var(--c-color-info-fill-loud);
    --c-color-border-loud: var(--c-color-info-border-loud);
    --c-color-on-loud: var(--c-color-info-on-loud);
  }

  :host([data-color='success']),
  [data-color='success'] {
    --c-color-fill-quiet: var(--c-color-success-fill-quiet);
    --c-color-border-quiet: var(--c-color-success-border-quiet);
    --c-color-on-quiet: var(--c-color-success-on-quiet);
    --c-color-fill-normal: var(--c-color-success-fill-normal);
    --c-color-border-normal: var(--c-color-success-border-normal);
    --c-color-on-normal: var(--c-color-success-on-normal);
    --c-color-fill-loud: var(--c-color-success-fill-loud);
    --c-color-border-loud: var(--c-color-success-border-loud);
    --c-color-on-loud: var(--c-color-success-on-loud);
  }

  :host([data-color='warning']),
  [data-color='warning'] {
    --c-color-fill-quiet: var(--c-color-warning-fill-quiet);
    --c-color-border-quiet: var(--c-color-warning-border-quiet);
    --c-color-on-quiet: var(--c-color-warning-on-quiet);
    --c-color-fill-normal: var(--c-color-warning-fill-normal);
    --c-color-border-normal: var(--c-color-warning-border-normal);
    --c-color-on-normal: var(--c-color-warning-on-normal);
    --c-color-fill-loud: var(--c-color-warning-fill-loud);
    --c-color-border-loud: var(--c-color-warning-border-loud);
    --c-color-on-loud: var(--c-color-warning-on-loud);
  }

  :host([data-color='danger']),
  [data-color='danger'] {
    --c-color-fill-quiet: var(--c-color-danger-fill-quiet);
    --c-color-border-quiet: var(--c-color-danger-border-quiet);
    --c-color-on-quiet: var(--c-color-danger-on-quiet);
    --c-color-fill-normal: var(--c-color-danger-fill-normal);
    --c-color-border-normal: var(--c-color-danger-border-normal);
    --c-color-on-normal: var(--c-color-danger-on-normal);
    --c-color-fill-loud: var(--c-color-danger-fill-loud);
    --c-color-border-loud: var(--c-color-danger-border-loud);
    --c-color-on-loud: var(--c-color-danger-on-loud);
  }
`;var j=a`
  :host([variant~='neutral']),
  [data-variant~='neutral'] {
    --c-color-fill-quiet: var(--c-color-neutral-fill-quiet);
    --c-color-border-quiet: var(--c-color-neutral-border-quiet);
    --c-color-on-quiet: var(--c-color-neutral-on-quiet);
    --c-color-fill-normal: var(--c-color-neutral-fill-normal);
    --c-color-border-normal: var(--c-color-neutral-border-normal);
    --c-color-on-normal: var(--c-color-neutral-on-normal);
    --c-color-fill-loud: var(--c-color-neutral-fill-loud);
    --c-color-border-loud: var(--c-color-neutral-border-loud);
    --c-color-on-loud: var(--c-color-neutral-on-loud);
  }

  :host([variant~='accent']),
  [data-variant~='accent'] {
    --c-color-fill-quiet: var(--c-color-accent-fill-quiet);
    --c-color-border-quiet: var(--c-color-accent-border-quiet);
    --c-color-on-quiet: var(--c-color-accent-on-quiet);
    --c-color-fill-normal: var(--c-color-accent-fill-normal);
    --c-color-border-normal: var(--c-color-accent-border-normal);
    --c-color-on-normal: var(--c-color-accent-on-normal);
    --c-color-fill-loud: var(--c-color-accent-fill-loud);
    --c-color-border-loud: var(--c-color-accent-border-loud);
    --c-color-on-loud: var(--c-color-accent-on-loud);
  }

  :host([variant~='info']),
  [data-variant~='info'] {
    --c-color-fill-quiet: var(--c-color-info-fill-quiet);
    --c-color-border-quiet: var(--c-color-info-border-quiet);
    --c-color-on-quiet: var(--c-color-info-on-quiet);
    --c-color-fill-normal: var(--c-color-info-fill-normal);
    --c-color-border-normal: var(--c-color-info-border-normal);
    --c-color-on-normal: var(--c-color-info-on-normal);
    --c-color-fill-loud: var(--c-color-info-fill-loud);
    --c-color-border-loud: var(--c-color-info-border-loud);
    --c-color-on-loud: var(--c-color-info-on-loud);
  }

  :host([variant~='success']),
  [data-variant~='success'] {
    --c-color-fill-quiet: var(--c-color-success-fill-quiet);
    --c-color-border-quiet: var(--c-color-success-border-quiet);
    --c-color-on-quiet: var(--c-color-success-on-quiet);
    --c-color-fill-normal: var(--c-color-success-fill-normal);
    --c-color-border-normal: var(--c-color-success-border-normal);
    --c-color-on-normal: var(--c-color-success-on-normal);
    --c-color-fill-loud: var(--c-color-success-fill-loud);
    --c-color-border-loud: var(--c-color-success-border-loud);
    --c-color-on-loud: var(--c-color-success-on-loud);
  }

  :host([variant~='warning']),
  [data-variant~='warning'] {
    --c-color-fill-quiet: var(--c-color-warning-fill-quiet);
    --c-color-border-quiet: var(--c-color-warning-border-quiet);
    --c-color-on-quiet: var(--c-color-warning-on-quiet);
    --c-color-fill-normal: var(--c-color-warning-fill-normal);
    --c-color-border-normal: var(--c-color-warning-border-normal);
    --c-color-on-normal: var(--c-color-warning-on-normal);
    --c-color-fill-loud: var(--c-color-warning-fill-loud);
    --c-color-border-loud: var(--c-color-warning-border-loud);
    --c-color-on-loud: var(--c-color-warning-on-loud);
  }

  :host([variant~='danger']),
  [data-variant~='danger'] {
    --c-color-fill-quiet: var(--c-color-danger-fill-quiet);
    --c-color-border-quiet: var(--c-color-danger-border-quiet);
    --c-color-on-quiet: var(--c-color-danger-on-quiet);
    --c-color-fill-normal: var(--c-color-danger-fill-normal);
    --c-color-border-normal: var(--c-color-danger-border-normal);
    --c-color-on-normal: var(--c-color-danger-on-normal);
    --c-color-fill-loud: var(--c-color-danger-fill-loud);
    --c-color-border-loud: var(--c-color-danger-border-loud);
    --c-color-on-loud: var(--c-color-danger-on-loud);
  }
`,te=class{constructor(e,t={}){this.host=e,this.options=t,this.observer=new MutationObserver(()=>{this.options.onChange?.(),this.host.requestUpdate()}),e.addController(this)}hostConnected(){this.options.onChange?.(),this.observer.observe(this.host,{childList:!0,subtree:!0,characterData:this.options.characterData??!1,attributes:!0,attributeFilter:[`slot`,...this.options.attributeFilter??[]]})}hostDisconnected(){this.observer.disconnect()}};function M(e,...t){return Array.from(e.children).some(e=>t.includes(e.slot))}var N=a`
  .cp-visually-hidden:not(:focus-within) {
    position: absolute !important;
    width: 1px !important;
    height: 1px !important;
    clip: rect(0 0 0 0) !important;
    clip-path: inset(50%) !important;
    border: none !important;
    overflow: hidden !important;
    white-space: nowrap !important;
    padding: 0 !important;
  }
`;function ne(e,t){return typeof requestIdleCallback==`function`?requestIdleCallback(e,t):window.setTimeout(e)}function re(e){typeof cancelIdleCallback==`function`?cancelIdleCallback(e):window.clearTimeout(e)}var ie=`kbd {
  box-sizing: border-box;
  min-inline-size: 1.75em;
  font-family: var(--c-font-body);
  font-size: .85em;
  font-weight: var(--font-weight-medium);
  text-align: center;
  white-space: nowrap;
  border: 1px solid color-mix(in srgb, currentcolor 30%, transparent);
  border-radius: var(--c-radius-sm);
  box-shadow: var(--c-shortcut-shadow, var(--c-shadow-2xs));
  border-block-end-width: 2px;
  padding-block: 0;
  padding-inline: .4em;
  line-height: 1.4;
  display: inline-block;
}
`,ae=class extends u{constructor(){super(),this.alt=!1,this.shift=!1,this.os=`Unknown`,this.os=this.detectOS()}connectedCallback(){super.connectedCallback(),this.os===`Unknown`&&(this.os=this.detectOS())}detectOS(){let e=navigator.platform.toLowerCase();return e.includes(`mac`)||/iphone|ipad|ipod/.test(e)?`Mac`:e.includes(`win`)?`Windows`:e.includes(`linux`)?`Linux`:`Unknown`}modifierKeys(){return this.os===`Mac`?[...this.alt?[{label:`⌥`,name:`Option`}]:[],...this.shift?[{label:`⇧`,name:`Shift`}]:[],{label:`⌘`,name:`Command`}]:[`Ctrl`,...this.alt?[`Alt`]:[],...this.shift?[`Shift`]:[]].map(e=>({label:e,name:e}))}render(){return i`<span class="shortcut"
      >${this.modifierKeys().map(e=>e.label===e.name?i`<kbd class="shortcut__key">${e.label}</kbd>`:i`<kbd class="shortcut__key"
              ><span aria-hidden="true">${e.label}</span
              ><span class="cp-visually-hidden">${e.name}</span></kbd
            >`)}<kbd class="shortcut__key"><slot></slot></kbd
    ></span>`}};ae.styles=[N,o(ie),a`
      :host {
        display: inline-flex;
      }

      .shortcut {
        display: inline-flex;
        gap: 0.25em;
      }
    `],n([c({type:Boolean})],ae.prototype,`alt`,void 0),n([c({type:Boolean})],ae.prototype,`shift`,void 0),n([c()],ae.prototype,`os`,void 0),customElements.get(`craft-shortcut`)||customElements.define(`craft-shortcut`,ae);var oe={ATTRIBUTE:1,CHILD:2,PROPERTY:3,BOOLEAN_ATTRIBUTE:4,EVENT:5,ELEMENT:6},se=e=>(...t)=>({_$litDirective$:e,values:t}),ce=class{constructor(e){}get _$AU(){return this._$AM._$AU}_$AT(e,t,n){this._$Ct=e,this._$AM=t,this._$Ci=n}_$AS(e,t){return this.update(e,t)}update(e,t){return this.render(...t)}},le=class extends ce{constructor(e){if(super(e),this.it=s,e.type!==oe.CHILD)throw Error(this.constructor.directiveName+`() can only be used in child bindings`)}render(e){if(e===s||e==null)return this._t=void 0,this.it=e;if(e===l)return e;if(typeof e!=`string`)throw Error(this.constructor.directiveName+`() called with a non-string value`);if(e===this.it)return this._t;this.it=e;let t=[e];return t.raw=t,this._t={_$litType$:this.constructor.resultType,strings:t,values:[]}}};le.directiveName=`unsafeHTML`,le.resultType=1;var ue=se(le),de=class extends le{};de.directiveName=`unsafeSVG`,de.resultType=2;var fe=se(de),pe=new Map;async function me(e,t){try{let n=await fetch(e,{mode:`cors`});if(!n.ok)return s;let r=document.createElement(`div`);r.innerHTML=await n.text();let a=r.firstElementChild;if(a?.tagName?.toLowerCase()!==`svg`)return s;if(a.setAttribute(`fill`,`currentColor`),a.setAttribute(`part`,`svg`),t){let e=a.getAttribute(`style`);a.setAttribute(`style`,e?`${e}; scale: -1 1`:`scale: -1 1`)}return i`${fe(a.outerHTML)}`}catch{return s}}function he(e,t=`classic`,n=`regular`,r=`/vendor/craft/icons`){let i=`solid`,a=n,o=e.endsWith(`.svg`)?e.split(`.svg`)[0]:e;if(e.includes(`/`)){let[t,...n]=e.split(`/`);a=t??a,o=n.join(`/`)}return a===`thin`?i=`thin`:a===`light`?i=`light`:a===`regular`?i=`regular`:a===`solid`&&(i=`solid`),(t===`brands`||a===`brands`)&&(i=`brands`),(t===`custom-icons`||a===`custom-icons`)&&(i=`custom-icons`),`${r}/${i}/${o}.svg`}function ge(e){return(t,n,r)=>{let i=e(t,n,r);if(i===null)return s;let{url:a,flip:o=!1}=typeof i==`string`?{url:i}:i,c=o?`${a}#flip`:a,l=pe.get(c);return l||(l=me(a,o),pe.set(c,l)),l.then(e=>(e===s&&pe.delete(c),e))}}var _e=ge(he);function ve(e){_e=e}function ye(e,t=`classic`,n=`regular`){return Promise.resolve(_e(e,t,n))}var P=new WeakSet,F=class extends u{constructor(...e){super(...e),_(this,P),this.appearance=`plain`,this._svg=s,this._hasSlottedContent=!1}connectedCallback(){super.connectedCallback(),this.appearance===`badge`&&!this.getAttribute(`data-color`)&&this.setAttribute(`data-color`,`warning`),this._hasSlottedContent=this.childElementCount>0}firstUpdated(){b(P,this,Se).call(this)}updated(e){super.updated(e),(e.has(`name`)||e.has(`family`)||e.has(`variant`))&&b(P,this,xe).call(this),e.has(`label`)&&this.hasUpdated&&b(P,this,Se).call(this)}_handleSlotChange(e){let t=e.target;this._hasSlottedContent=t.assignedElements({flatten:!0}).length>0}render(){return i`
      <slot @slotchange=${this._handleSlotChange}></slot>
      ${this._hasSlottedContent?s:this._svg}
    `}static get styles(){return[a`
        :host {
          box-sizing: content-box;
          display: inline-flex;
          align-items: center;
          justify-content: center;
          vertical-align: -0.125em;
          width: 1.25em;
          height: 1em;
          font-size: var(
            --c-icon-size,
            var(--c-size-icon-sm, calc(12rem / 16))
          );
        }

        :host([data-color]) {
          color: var(--c-color-fill-loud);
        }

        :host(
          :is(
            [name='wrench'],
            [name='tool'],
            [name='arrow-up-right-from-square'],
            [name='external'],
            [name='check'],
            [name='circle-check'],
            [name='done'],
            [name='square-check'],
            [name='check-double'],
            [name='magnifying-glass'],
            [name='search']
          ):dir(rtl)
        ) {
          scale: -1 1;
        }

        svg,
        ::slotted(svg) {
          height: 1em;
          width: auto;
          overflow: visible;
        }

        :host([appearance~='badge']) {
          border: 1px solid var(--c-color-border-quiet);
          color: var(--c-color-on-quiet);
          background-color: var(--c-color-fill-quiet);
          border-radius: var(--c-radius-sm);
          width: 1.6em;
          height: 1.6em;

          svg {
            width: 0.9em;
          }
        }

        :host([appearance~='badge']) ::slotted(svg) {
          width: 0.9em;
        }
      `]}};function be(){return this.name?{name:this.name,family:this.family??`classic`,variant:this.variant??`solid`}:null}async function xe(){let e=b(P,this,be).call(this);if(e===null){this._svg=s;return}let t;try{t=await ye(e.name,e.family,e.variant)}catch(e){console.error(e),t=s}let n=b(P,this,be).call(this);n!==null&&e.name===n.name&&e.family===n.family&&e.variant===n.variant&&(this._svg=t)}function Se(){typeof this.label==`string`&&this.label.length>0?(this.setAttribute(`role`,`img`),this.setAttribute(`aria-label`,this.label),this.removeAttribute(`aria-hidden`)):(this.removeAttribute(`role`),this.removeAttribute(`aria-label`),this.setAttribute(`aria-hidden`,`true`))}n([c({reflect:!0})],F.prototype,`name`,void 0),n([c({reflect:!0})],F.prototype,`family`,void 0),n([c({reflect:!0})],F.prototype,`variant`,void 0),n([c()],F.prototype,`label`,void 0),n([c({reflect:!0})],F.prototype,`appearance`,void 0),n([d()],F.prototype,`_svg`,void 0),n([d()],F.prototype,`_hasSlottedContent`,void 0),customElements.get(`craft-icon`)||customElements.define(`craft-icon`,F);var Ce=class extends u{constructor(...e){super(...e),this.debug=!1}render(){return i`<slot></slot>`}};Ce.styles=a`
    :host(:not([debug])) {
      position: absolute;
      width: 1px;
      height: 1px;
      overflow: hidden;
      clip: rect(0 0 0 0);
      clip-path: inset(50%);
      white-space: nowrap;
    }
  `,n([c({type:Boolean,reflect:!0})],Ce.prototype,`debug`,void 0),customElements.get(`craft-visually-hidden`)||customElements.define(`craft-visually-hidden`,Ce);var I=se(class extends ce{constructor(e){if(super(e),e.type!==oe.ATTRIBUTE||e.name!==`class`||e.strings?.length>2)throw Error("`classMap()` can only be used in the `class` attribute and must be the only part in the attribute.")}render(e){return` `+Object.keys(e).filter(t=>e[t]).join(` `)+` `}update(e,[t]){if(this.st===void 0){this.st=new Set,e.strings!==void 0&&(this.nt=new Set(e.strings.join(` `).split(/\s/).filter(e=>e!==``)));for(let e in t)t[e]&&!this.nt?.has(e)&&this.st.add(e);return this.render(t)}let n=e.element.classList;for(let e of this.st)e in t||(n.remove(e),this.st.delete(e));for(let e in t){let r=!!t[e];r===this.st.has(e)||this.nt?.has(e)||(r?(n.add(e),this.st.add(e)):(n.remove(e),this.st.delete(e)))}return l}}),we=a`
  :host {
    --_size: var(--size, 24px);
  }

  .wrapper {
    display: inline-flex;
    justify-content: center;
  }

  .wrapper:focus-visible {
    outline: var(--c-focus-outline-width) solid var(--c-color-focus-outline);
    outline-offset: var(--c-focus-outline-offset);
  }

  .hidden {
    display: none;
  }

  @keyframes rotator {
    0% {
      transform: rotate(0);
    }

    100% {
      transform: rotate(1turn);
    }
  }

  .spinner {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: var(--_size);
    height: var(--_size);
  }

  .spinner:before {
    display: block;
    content: '';
    font-size: 0;
    animation: rotator 0.7s linear infinite;
    box-sizing: border-box;
    width: 100%;
    height: 100%;
    border-radius: 50%;
    border: var(--c-spinner-stroke-width, 2px) solid transparent;
    border-inline-end-color: currentcolor;
    border-block-end-color: currentcolor;
    opacity: 0.8;
  }

  /* Forced colors would paint the transparent borders too, closing the ring. */
  @media (forced-colors: active) {
    .spinner:before {
      forced-color-adjust: none;
      border-color: Canvas;
      border-inline-end-color: CanvasText;
      border-block-end-color: CanvasText;
      opacity: 1;
    }
  }

  @media (prefers-reduced-motion: reduce) {
    .spinner:before {
      animation: none;
    }
  }
`,Te=class extends u{constructor(...e){super(...e),this.visible=!0,this.label=``}show(){this.visible=!0,this.dispatchEvent(new CustomEvent(`craft-show`))}hide(){this.visible=!1,this.dispatchEvent(new CustomEvent(`craft-hide`))}focus(){this.wrapper?.focus()}render(){return i`
      <div
        tabindex="-1"
        class="${I({wrapper:!0,hidden:!this.visible})}"
      >
        <div class="spinner"></div>
        <span class="cp-visually-hidden"><slot>${this.label}</slot></span>
      </div>
    `}};Te.styles=[N,we],n([c({reflect:!0,type:Boolean})],Te.prototype,`visible`,void 0),n([c()],Te.prototype,`label`,void 0),n([p(`.wrapper`)],Te.prototype,`wrapper`,void 0),customElements.get(`craft-spinner`)||customElements.define(`craft-spinner`,Te);function Ee(e){if(typeof e!=`string`)return e;try{return JSON.parse(e)}catch{return null}}function De(e,{trigger:t,sourceEvent:n}){let r={...e??{},...n?{sourceEvent:n}:{}};if(t){r.trigger=t;let e;Object.defineProperty(r,"returnFocus",{enumerable:!0,get:()=>e??=T(t)})}return r}async function Oe(e,t={}){switch(e.type){case`clipboard`:await navigator.clipboard.writeText(e.value);break;case`http`:{let n=!1;if(e.deletionBlockers){let t=await Me(e.deletionBlockers);if(!t)return;n=t!==!0}if(e.confirm&&!n&&!await Ae(e.confirm,t.trigger)||e.requireElevatedSession&&!await je())return;t.onRequest?.();let r=await fetch(e.url,{method:e.method||`POST`,headers:{"Content-Type":`application/json`,Accept:`application/json`},body:e.body?JSON.stringify(e.body):void 0}),i=await r.json().catch(()=>({}));if(!r.ok)throw Error(i.message??`Request failed`);for(let e of Array.isArray(i.messages)?i.messages:[])window.dispatchEvent(new CustomEvent(`craft-message`,{detail:e}));return typeof i.redirect==`string`&&i.redirect&&Ne(i.redirect),i}case`event`:if(e.confirm&&!await Ae(e.confirm,t.trigger))return;window.dispatchEvent(new CustomEvent(e.name,{detail:De(e.detail,t)}));break;case`download`:{if(e.confirm&&!await Ae(e.confirm,t.trigger)||e.requireElevatedSession&&!await je())return;if(e.method&&e.method!==`GET`){let t=await S.request({url:e.url,method:e.method,data:e.body,responseType:`blob`}),n=String(t.headers[`content-disposition`]??``),r=/filename\*?=(?:UTF-8'')?"?([^";]+)"?/i.exec(n),i=e.filename??(r?.[1]?ke(r[1]):`download`),a=URL.createObjectURL(t.data),o=document.createElement(`a`);o.href=a,o.download=i,document.body.appendChild(o),o.click(),o.remove(),URL.revokeObjectURL(a);break}let n=document.createElement(`a`);n.href=e.url,n.download=e.filename??``,n.click();break}default:throw Error(`Unknown action type: ${e.type}`)}}function ke(e){try{return decodeURIComponent(e)}catch{return e}}function Ae(t,n){let{message:r,label:i,confirmLabel:a,variant:o}=typeof t==`string`?{message:t}:t;return C({label:i||w(n)||e(`Confirm action`),message:r,confirmLabel:a||i||e(`Continue`),variant:o??(/(^|\s)danger(-plain)?(\s|$)/.test(n?.getAttribute(`variant`)??``)?`danger`:`primary`)})}async function je(){let e={};return window.dispatchEvent(new CustomEvent(`craft:require-elevated-session`,{detail:e})),e.confirmed??!0}async function Me(e){let t={...e};return window.dispatchEvent(new CustomEvent(`craft:check-deletion-blockers`,{detail:t})),t.result??!0}function Ne(e){window.dispatchEvent(new CustomEvent(`action:redirect`,{cancelable:!0,detail:{url:e}}))&&window.location.assign(e)}var Pe={Neutral:`neutral`,Success:`success`,Warning:`warning`,Danger:`danger`,Info:`info`},Fe=Object.values(Pe),Ie=e=>e??s,Le=a`
  :host {
    display: contents;
  }

  :host([hidden]) {
    display: none;
  }

  .action-item {
    color: var(--c-color-on-quiet, inherit);
    background-color: transparent;

    font: inherit;
    text-align: start;
    display: flex;
    width: 100%;
    align-items: center;
    text-decoration: none;
    padding-inline: var(--c-spacing-sm);
    padding-block: var(--c-spacing-sm);
    border-radius: var(--c-radius-md);
    position: relative;
    border: 1px solid transparent;
  }

  @media (hover: hover) {
    :host(:hover:not([active])) .action-item:not([aria-disabled='true']) {
      background-color: var(
        --c-color-fill-quiet,
        var(--c-color-neutral-fill-quiet)
      );
      color: var(--c-color-on-quiet, var(--c-color-neutral-on-quiet));
    }
  }

  /* Matches the main navigation's current item. */
  :host([active]) .action-item {
    background-color: var(--c-color-accent-fill-quiet);
    border-color: var(--c-color-accent-border-loud);
    color: var(--c-color-accent-on-quiet);
  }

  .action-item[aria-disabled='true'] {
    opacity: 0.5;
  }

  .action-item:not([aria-disabled='true']) {
    cursor: pointer;
  }

  .action-item__check,
  .action-item__icon,
  .action-item__suffix {
    min-height: 1lh;
  }

  .action-item__check,
  .action-item__icon {
    min-width: 1lh;
    display: inline-grid;
    place-items: center;
    align-self: start;
  }

  .action-item__check {
    aspect-ratio: 1;
  }

  .action-item__suffix {
    align-self: center;
  }

  craft-shortcut {
    margin-inline-start: var(--c-spacing-sm);
  }

  .action-item__label {
    flex: 1 1 auto;
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    margin-inline: var(--c-spacing-sm);
  }

  :host([variant='danger']) .action-item {
    color: var(--c-color-on-quiet);
  }

  @media (hover: hover) {
    :host(:hover[variant='danger']:not([active]))
      .action-item:not([aria-disabled='true']) {
      background-color: var(--c-color-fill-quiet);
      color: var(--c-color-on-quiet);
    }
  }
`,Re=new Set,ze;function Be(e){Re.add(e),ze??=ne(He)}function Ve(e){Re.delete(e),!Re.size&&ze!==void 0&&(re(ze),ze=void 0)}function He(e){ze=void 0;for(let t of Re)if(t.renderNow(),e&&e.timeRemaining()<=0)break;Re.size&&(ze=ne(He))}var Ue=new WeakSet,We=new WeakMap,L=class extends ee(u){constructor(...e){super(...e),_(this,Ue),this.icon=null,this.iconColor=null,this.href=null,this.target=null,this.rel=null,this.disabled=!1,this.variant=Pe.Neutral,this.checked=!1,this.active=!1,this.current=!1,this.type=`button`,this.action=null,this.feedback=null,this.feedbackDuration=1e3,this.state=O.Idle,this.feedbackMessage=null,this._resetStateTimeout=null,x(this,We,null),this._blockDisabledClick=e=>{this.disabled&&(e.preventDefault(),e.stopImmediatePropagation())},this._hasNestedControl=!1,this._lightDom=new te(this,{onChange:()=>this._checkSuffixForControls()})}connectedCallback(){super.connectedCallback(),this.addEventListener(`click`,this._blockDisabledClick,{capture:!0}),this.addEventListener(`click`,this),v(We,this)&&(b(Ue,this,Ke).call(this)?Be(this):this.renderNow())}disconnectedCallback(){super.disconnectedCallback(),this.removeEventListener(`click`,this._blockDisabledClick,{capture:!0}),this.removeEventListener(`click`,this),this._clearResetStateTimeout(),Ve(this)}focus(e){let t=this.shadowRoot?.querySelector(`[part="control"]`);t?t.focus(e):super.focus(e)}scheduleUpdate(){return this.hasUpdated||!b(Ue,this,Ke).call(this)?super.scheduleUpdate():new Promise(e=>{y(We,this,()=>{y(We,this,null),Ve(this),e()}),Be(this)}).then(()=>super.scheduleUpdate())}renderNow(){v(We,this)&&(v(We,this).call(this),this.performUpdate())}_clearResetStateTimeout(){this._resetStateTimeout!==null&&(clearTimeout(this._resetStateTimeout),this._resetStateTimeout=null)}setState(e,t={}){this.state=e,this.feedbackMessage=t.message??null,this.dispatchEvent(new CustomEvent(`craft-state-change`,{bubbles:!0,composed:!0,detail:{state:e,actionType:Ee(this.action)?.type,...t}}))}async handleEvent(e){if(this.disabled){e.preventDefault();return}let t=Ee(this.action);if(e.type===`click`&&t)try{let n=await Oe(t,{trigger:this,sourceEvent:e,onRequest:()=>this.setState(O.Loading)});this.setState(O.Success,{...this.feedback?.success,...n?{data:n}:{}})}catch(e){this.setState(O.Error,{message:e.message,...this.feedback?.error||{}})}finally{this._clearResetStateTimeout(),this._resetStateTimeout=setTimeout(()=>{this._resetStateTimeout=null,this.setState(O.Idle)},this.feedbackDuration)}}renderCheckbox(){return i`<span class="action-item__check">
      <slot name="checkmark">
        ${this.checked?i`<craft-icon name="check"></craft-icon>`:s}
      </slot>
    </span>`}renderIcon(){switch(this.state){case O.Loading:return i`<craft-spinner
          style="--size: 0.8em"
          inert
        ></craft-spinner>`;case O.Success:return i`<craft-icon
          name="circle-check"
          style="color: var(--c-color-success-on-normal)"
        ></craft-icon>`;case O.Error:return i`<craft-icon
          name="xmark"
          style="color: var(--c-color-danger-on-normal)"
        ></craft-icon>`;default:return i`
          <slot name="icon">
            ${this.icon?i`<craft-icon
                    name="${this.icon}"
                    style="${this.iconColor?`color: ${b(Ue,this,Ge).call(this,this.iconColor)}`:s}"
                  ></craft-icon>`:s}
          </slot>
        `}}renderPrefix(){let e=!!this.querySelector(`[slot="icon"]`)||!!this.icon,t=!!this.querySelector(`[slot="prefix"]`);return i`
      ${this.type===`checkbox`?this.renderCheckbox():s}
      ${t?i`<slot name="prefix" part="prefix"></slot>`:s}
      ${e?i`<div class="action-item__icon">${this.renderIcon()}</div>`:s}
    `}_checkSuffixForControls(){this._hasNestedControl=Array.from(this.children).some(e=>e.slot===`suffix`&&e.matches(`a[href], button, input, select, textarea, [tabindex]:not([tabindex="-1"]), craft-button, craft-action-item, craft-checkbox, craft-switch`))}renderBody(){return i`
      ${this.renderPrefix()}

      <span class="action-item__label">
        ${this.feedbackMessage?this.feedbackMessage:i`<slot></slot>`}
      </span>

      <span
        class="${I({"action-item__suffix":!0,"a11y-error":this._hasNestedControl})}"
      >
        <slot name="suffix"></slot>
        ${this.shortcutKeys?i`<craft-shortcut
                ?alt="${this.shortcutKeys.alt}"
                ?shift="${this.shortcutKeys.shift}"
                >${this.shortcutKeys.key}</craft-shortcut
              >`:s}
      </span>
    `}render(){let e=g(this.href,this.target);return this.href?i`
          <a
            part="control"
            class="${I({"action-item":!0,"action-item--checkbox":this.type===`checkbox`})}"
            href="${this.href}"
            aria-current="${this.current?`true`:s}"
            aria-disabled="${this.disabled?`true`:s}"
            aria-keyshortcuts="${this.shortcutAriaKeys??s}"
            target="${Ie(e??void 0)}"
            rel="${Ie(this.rel??(e===`_blank`?`noopener`:null)??void 0)}"
          >
            ${this.renderBody()}${!this.target&&e?i`<span class="cp-visually-hidden">${m()}</span>`:s}
          </a>
        `:i`
          <button
            type="button"
            part="control"
            class="${I({"action-item":!0,"action-item--checkbox":this.type===`checkbox`})}"
            aria-current="${this.current?`true`:s}"
            aria-keyshortcuts="${this.shortcutAriaKeys??s}"
            aria-disabled="${this.disabled?`true`:s}"
          >
            ${this.renderBody()}
          </button>
        `}};function Ge(e){return e.startsWith(`--`)?`var(${e}, currentColor)`:e===`black`||e===`white`?`var(--c-text-default)`:`var(--c-color-${e}-border-normal, currentColor)`}function Ke(){let e=this.closest(`craft-action-menu`);if(!e||e.open)return!1;let t=this;for(;t.parentElement!==e;)t=t.parentElement;return t.slot!==`invoker`}L.styles=[A,j,k,N,Le],L.shadowRootOptions={...u.shadowRootOptions,delegatesFocus:!0},n([c()],L.prototype,`icon`,void 0),n([c({attribute:`icon-color`})],L.prototype,`iconColor`,void 0),n([c()],L.prototype,`href`,void 0),n([c()],L.prototype,`target`,void 0),n([c()],L.prototype,`rel`,void 0),n([c({type:Boolean})],L.prototype,`disabled`,void 0),n([c({reflect:!0})],L.prototype,`variant`,void 0),n([c({type:Boolean})],L.prototype,`checked`,void 0),n([c({type:Boolean,reflect:!0})],L.prototype,`active`,void 0),n([c({type:Boolean})],L.prototype,`current`,void 0),n([c()],L.prototype,`type`,void 0),n([c({type:Object})],L.prototype,`action`,void 0),n([c({type:Object})],L.prototype,`feedback`,void 0),n([c({type:Number,attribute:`feedback-duration`})],L.prototype,`feedbackDuration`,void 0),n([d()],L.prototype,`state`,void 0),n([d()],L.prototype,`feedbackMessage`,void 0),n([d()],L.prototype,`_hasNestedControl`,void 0),customElements.get(`craft-action-item`)||customElements.define(`craft-action-item`,L);function qe(e=``){let t=Math.random().toString(36).slice(2,12);return e?`${e}-${t}`:t}var Je=!1,Ye=!1;window.addEventListener(`keydown`,e=>{e.key===`Enter`&&(Je=!0)},!0),window.addEventListener(`keyup`,e=>{e.key===`Enter`&&(Je=!1)},!0),window.addEventListener(`blur`,()=>{Je=!1});function Xe(){if(!Je||Ye)return;Ye=!0;let e=()=>{Ye=!1,window.removeEventListener(`keyup`,t,!0),window.removeEventListener(`keydown`,n,!0),window.removeEventListener(`blur`,e)},t=t=>{t.key===`Enter`&&(t.preventDefault(),t.stopImmediatePropagation(),e())},n=t=>{t.key===`Enter`&&!t.repeat&&e()};window.addEventListener(`keyup`,t,!0),window.addEventListener(`keydown`,n,!0),window.addEventListener(`blur`,e)}function Ze(e,...t){let n=e.relatedTarget;if(!(n instanceof Node))return!1;for(let e=n;e;e=et(e))if(t.includes(e))return!0;return!1}function Qe(e,t){for(let n=t;n;n=et(n))if(n===e)return!0;return!1}function $e(e){let t=e.getRootNode().activeElement;return!(!t||t!==e&&!e.contains(t))}function et(e){let t=`assignedSlot`in e?e.assignedSlot:null;if(t)return t;let n=e.parentNode;return n instanceof ShadowRoot?n.host:n}var tt=new WeakSet;function nt(e){tt.add(e)}function rt(e){return tt.has(e)}var it=new WeakMap;function at(e,t){it.set(e,[...it.get(e)??[],t])}function ot(e,t){return(it.get(e)??[]).some(e=>{for(let n=et(e);n;n=et(n))if(n===t)return!0;return!1})}var st=new WeakMap;function ct(e){let t=!!e.open;t!==(st.get(e)??!1)&&(st.set(e,t),e.dispatchEvent(new CustomEvent(t?`craft-show`:`craft-hide`,{bubbles:!0,composed:!0})),e.updateComplete.then(()=>{!!e.open===t&&e.dispatchEvent(new CustomEvent(t?`craft-after-show`:`craft-after-hide`,{bubbles:!0,composed:!0}))}))}function lt(){return[{name:`computeStyles`,options:{gpuAcceleration:!1}},{name:`containingBlockCorrection`,enabled:!0,phase:`afterWrite`,fn:({state:e})=>{let t=e.elements.popper,n=parseFloat(t.style.left),r=parseFloat(t.style.top);if(Number.isNaN(n)||Number.isNaN(r))return;let i=t.getBoundingClientRect(),a=i.x-n,o=i.y-r;(a!==0||o!==0)&&(t.style.left=`${n-a}px`,t.style.top=`${r-o}px`)}}]}var ut=typeof HTMLElement<`u`&&typeof HTMLElement.prototype.showPopover==`function`;function dt(e){e.toggleAttribute(`data-open`,!0),ut&&!e.matches(`:popover-open`)&&e.showPopover()}function ft(e){ut&&e.matches(`:popover-open`)&&e.hidePopover(),e.removeAttribute(`data-open`)}function pt(e,t){if(getComputedStyle(t).direction!==`rtl`)return e;let[n,r]=e.split(`-`);if(n===`left`||n===`right`){let e=n===`left`?`right`:`left`;return r?`${e}-${r}`:e}return r===`start`||r===`end`?`${n}-${r===`start`?`end`:`start`}`:e}function mt(e){return[{name:`preventOverflow`,options:{padding:8}},{name:`flip`,options:{padding:16}},{name:`offset`,options:{offset:[0,e]}},{name:`arrow`,enabled:!1},...lt()]}var ht=a`
  .overlay-layer {
    position: fixed;
    inset: auto;
    z-index: var(--c-layer-popover, 9999);
    margin: 0;
    padding: 0;
    border: 0;
    background: none;
    color: inherit;
    overflow: visible;
    width: auto;
    height: auto;
  }

  .overlay-layer:not([data-open]) {
    display: none;
  }
`,gt=`bottom`,_t=`right`,vt=`left`,yt=`auto`,bt=[`top`,gt,_t,vt],xt=`start`,St=`clippingParents`,Ct=`viewport`,wt=`popper`,Tt=`reference`,Et=bt.reduce(function(e,t){return e.concat([t+`-`+xt,t+`-end`])},[]),Dt=[].concat(bt,[yt]).reduce(function(e,t){return e.concat([t,t+`-`+xt,t+`-end`])},[]),Ot=[`beforeRead`,`read`,`afterRead`,`beforeMain`,`main`,`afterMain`,`beforeWrite`,`write`,`afterWrite`];function kt(e){return e?(e.nodeName||``).toLowerCase():null}function R(e){if(e==null)return window;if(e.toString()!==`[object Window]`){var t=e.ownerDocument;return t&&t.defaultView||window}return e}function At(e){return e instanceof R(e).Element||e instanceof Element}function z(e){return e instanceof R(e).HTMLElement||e instanceof HTMLElement}function jt(e){return typeof ShadowRoot>`u`?!1:e instanceof R(e).ShadowRoot||e instanceof ShadowRoot}function Mt(e){var t=e.state;Object.keys(t.elements).forEach(function(e){var n=t.styles[e]||{},r=t.attributes[e]||{},i=t.elements[e];z(i)&&kt(i)&&(Object.assign(i.style,n),Object.keys(r).forEach(function(e){var t=r[e];t===!1?i.removeAttribute(e):i.setAttribute(e,t===!0?``:t)}))})}function Nt(e){var t=e.state,n={popper:{position:t.options.strategy,left:`0`,top:`0`,margin:`0`},arrow:{position:`absolute`},reference:{}};return Object.assign(t.elements.popper.style,n.popper),t.styles=n,t.elements.arrow&&Object.assign(t.elements.arrow.style,n.arrow),function(){Object.keys(t.elements).forEach(function(e){var r=t.elements[e],i=t.attributes[e]||{},a=Object.keys(t.styles.hasOwnProperty(e)?t.styles[e]:n[e]).reduce(function(e,t){return e[t]=``,e},{});z(r)&&kt(r)&&(Object.assign(r.style,a),Object.keys(i).forEach(function(e){r.removeAttribute(e)}))})}}var Pt={name:`applyStyles`,enabled:!0,phase:`write`,fn:Mt,effect:Nt,requires:[`computeStyles`]};function Ft(e){return e.split(`-`)[0]}var It=Math.max,Lt=Math.min,Rt=Math.round;function zt(){var e=navigator.userAgentData;return e!=null&&e.brands&&Array.isArray(e.brands)?e.brands.map(function(e){return e.brand+`/`+e.version}).join(` `):navigator.userAgent}function Bt(){return!/^((?!chrome|android).)*safari/i.test(zt())}function Vt(e,t,n){t===void 0&&(t=!1),n===void 0&&(n=!1);var r=e.getBoundingClientRect(),i=1,a=1;t&&z(e)&&(i=e.offsetWidth>0&&Rt(r.width)/e.offsetWidth||1,a=e.offsetHeight>0&&Rt(r.height)/e.offsetHeight||1);var o=(At(e)?R(e):window).visualViewport,s=!Bt()&&n,c=(r.left+(s&&o?o.offsetLeft:0))/i,l=(r.top+(s&&o?o.offsetTop:0))/a,u=r.width/i,d=r.height/a;return{width:u,height:d,top:l,right:c+u,bottom:l+d,left:c,x:c,y:l}}function Ht(e){var t=Vt(e),n=e.offsetWidth,r=e.offsetHeight;return Math.abs(t.width-n)<=1&&(n=t.width),Math.abs(t.height-r)<=1&&(r=t.height),{x:e.offsetLeft,y:e.offsetTop,width:n,height:r}}function Ut(e,t){var n=t.getRootNode&&t.getRootNode();if(e.contains(t))return!0;if(n&&jt(n)){var r=t;do{if(r&&e.isSameNode(r))return!0;r=r.parentNode||r.host}while(r)}return!1}function Wt(e){return R(e).getComputedStyle(e)}function Gt(e){return[`table`,`td`,`th`].indexOf(kt(e))>=0}function Kt(e){return((At(e)?e.ownerDocument:e.document)||window.document).documentElement}function qt(e){return kt(e)===`html`?e:e.assignedSlot||e.parentNode||(jt(e)?e.host:null)||Kt(e)}function Jt(e){return!z(e)||Wt(e).position===`fixed`?null:e.offsetParent}function Yt(e){var t=/firefox/i.test(zt());if(/Trident/i.test(zt())&&z(e)&&Wt(e).position===`fixed`)return null;var n=qt(e);for(jt(n)&&(n=n.host);z(n)&&[`html`,`body`].indexOf(kt(n))<0;){var r=Wt(n);if(r.transform!==`none`||r.perspective!==`none`||r.contain===`paint`||[`transform`,`perspective`].indexOf(r.willChange)!==-1||t&&r.willChange===`filter`||t&&r.filter&&r.filter!==`none`)return n;n=n.parentNode}return null}function Xt(e){for(var t=R(e),n=Jt(e);n&&Gt(n)&&Wt(n).position===`static`;)n=Jt(n);return n&&(kt(n)===`html`||kt(n)===`body`&&Wt(n).position===`static`)?t:n||Yt(e)||t}function Zt(e){return[`top`,`bottom`].indexOf(e)>=0?`x`:`y`}function Qt(e,t,n){return It(e,Lt(t,n))}function $t(e,t,n){var r=Qt(e,t,n);return r>n?n:r}function en(){return{top:0,right:0,bottom:0,left:0}}function tn(e){return Object.assign({},en(),e)}function nn(e,t){return t.reduce(function(t,n){return t[n]=e,t},{})}var rn=function(e,t){return e=typeof e==`function`?e(Object.assign({},t.rects,{placement:t.placement})):e,tn(typeof e==`number`?nn(e,bt):e)};function an(e){var t,n=e.state,r=e.name,i=e.options,a=n.elements.arrow,o=n.modifiersData.popperOffsets,s=Ft(n.placement),c=Zt(s),l=[`left`,`right`].indexOf(s)>=0?`height`:`width`;if(a&&o){var u=rn(i.padding,n),d=Ht(a),f=c===`y`?`top`:vt,p=c===`y`?gt:_t,m=n.rects.reference[l]+n.rects.reference[c]-o[c]-n.rects.popper[l],h=o[c]-n.rects.reference[c],g=Xt(a),_=g?c===`y`?g.clientHeight||0:g.clientWidth||0:0,v=m/2-h/2,y=u[f],b=_-d[l]-u[p],x=_/2-d[l]/2+v,S=Qt(y,x,b),C=c;n.modifiersData[r]=(t={},t[C]=S,t.centerOffset=S-x,t)}}function on(e){var t=e.state,n=e.options.element,r=n===void 0?`[data-popper-arrow]`:n;r!=null&&(typeof r==`string`&&(r=t.elements.popper.querySelector(r),!r)||Ut(t.elements.popper,r)&&(t.elements.arrow=r))}var sn={name:`arrow`,enabled:!0,phase:`main`,fn:an,effect:on,requires:[`popperOffsets`],requiresIfExists:[`preventOverflow`]};function cn(e){return e.split(`-`)[1]}var ln={top:`auto`,right:`auto`,bottom:`auto`,left:`auto`};function un(e,t){var n=e.x,r=e.y,i=t.devicePixelRatio||1;return{x:Rt(n*i)/i||0,y:Rt(r*i)/i||0}}function dn(e){var t,n=e.popper,r=e.popperRect,i=e.placement,a=e.variation,o=e.offsets,s=e.position,c=e.gpuAcceleration,l=e.adaptive,u=e.roundOffsets,d=e.isFixed,f=o.x,p=f===void 0?0:f,m=o.y,h=m===void 0?0:m,g=typeof u==`function`?u({x:p,y:h}):{x:p,y:h};p=g.x,h=g.y;var _=o.hasOwnProperty(`x`),v=o.hasOwnProperty(`y`),y=vt,b=`top`,x=window;if(l){var S=Xt(n),C=`clientHeight`,w=`clientWidth`;if(S===R(n)&&(S=Kt(n),Wt(S).position!==`static`&&s===`absolute`&&(C=`scrollHeight`,w=`scrollWidth`)),S=S,i===`top`||(i===`left`||i===`right`)&&a===`end`){b=gt;var T=d&&S===x&&x.visualViewport?x.visualViewport.height:S[C];h-=T-r.height,h*=c?1:-1}if(i===`left`||(i===`top`||i===`bottom`)&&a===`end`){y=_t;var E=d&&S===x&&x.visualViewport?x.visualViewport.width:S[w];p-=E-r.width,p*=c?1:-1}}var D=Object.assign({position:s},l&&ln),O=u===!0?un({x:p,y:h},R(n)):{x:p,y:h};if(p=O.x,h=O.y,c){var k;return Object.assign({},D,(k={},k[b]=v?`0`:``,k[y]=_?`0`:``,k.transform=(x.devicePixelRatio||1)<=1?`translate(`+p+`px, `+h+`px)`:`translate3d(`+p+`px, `+h+`px, 0)`,k))}return Object.assign({},D,(t={},t[b]=v?h+`px`:``,t[y]=_?p+`px`:``,t.transform=``,t))}function fn(e){var t=e.state,n=e.options,r=n.gpuAcceleration,i=r===void 0||r,a=n.adaptive,o=a===void 0||a,s=n.roundOffsets,c=s===void 0||s,l={placement:Ft(t.placement),variation:cn(t.placement),popper:t.elements.popper,popperRect:t.rects.popper,gpuAcceleration:i,isFixed:t.options.strategy===`fixed`};t.modifiersData.popperOffsets!=null&&(t.styles.popper=Object.assign({},t.styles.popper,dn(Object.assign({},l,{offsets:t.modifiersData.popperOffsets,position:t.options.strategy,adaptive:o,roundOffsets:c})))),t.modifiersData.arrow!=null&&(t.styles.arrow=Object.assign({},t.styles.arrow,dn(Object.assign({},l,{offsets:t.modifiersData.arrow,position:`absolute`,adaptive:!1,roundOffsets:c})))),t.attributes.popper=Object.assign({},t.attributes.popper,{"data-popper-placement":t.placement})}var pn={name:`computeStyles`,enabled:!0,phase:`beforeWrite`,fn,data:{}},mn={passive:!0};function hn(e){var t=e.state,n=e.instance,r=e.options,i=r.scroll,a=i===void 0||i,o=r.resize,s=o===void 0||o,c=R(t.elements.popper),l=[].concat(t.scrollParents.reference,t.scrollParents.popper);return a&&l.forEach(function(e){e.addEventListener(`scroll`,n.update,mn)}),s&&c.addEventListener(`resize`,n.update,mn),function(){a&&l.forEach(function(e){e.removeEventListener(`scroll`,n.update,mn)}),s&&c.removeEventListener(`resize`,n.update,mn)}}var gn={name:`eventListeners`,enabled:!0,phase:`write`,fn:function(){},effect:hn,data:{}},_n={left:`right`,right:`left`,bottom:`top`,top:`bottom`};function vn(e){return e.replace(/left|right|bottom|top/g,function(e){return _n[e]})}var yn={start:`end`,end:`start`};function bn(e){return e.replace(/start|end/g,function(e){return yn[e]})}function xn(e){var t=R(e);return{scrollLeft:t.pageXOffset,scrollTop:t.pageYOffset}}function Sn(e){return Vt(Kt(e)).left+xn(e).scrollLeft}function Cn(e,t){var n=R(e),r=Kt(e),i=n.visualViewport,a=r.clientWidth,o=r.clientHeight,s=0,c=0;if(i){a=i.width,o=i.height;var l=Bt();(l||!l&&t===`fixed`)&&(s=i.offsetLeft,c=i.offsetTop)}return{width:a,height:o,x:s+Sn(e),y:c}}function wn(e){var t=Kt(e),n=xn(e),r=e.ownerDocument?.body,i=It(t.scrollWidth,t.clientWidth,r?r.scrollWidth:0,r?r.clientWidth:0),a=It(t.scrollHeight,t.clientHeight,r?r.scrollHeight:0,r?r.clientHeight:0),o=-n.scrollLeft+Sn(e),s=-n.scrollTop;return Wt(r||t).direction===`rtl`&&(o+=It(t.clientWidth,r?r.clientWidth:0)-i),{width:i,height:a,x:o,y:s}}function Tn(e){var t=Wt(e),n=t.overflow,r=t.overflowX,i=t.overflowY;return/auto|scroll|overlay|hidden/.test(n+i+r)}function En(e){return[`html`,`body`,`#document`].indexOf(kt(e))>=0?e.ownerDocument.body:z(e)&&Tn(e)?e:En(qt(e))}function Dn(e,t){t===void 0&&(t=[]);var n=En(e),r=n===e.ownerDocument?.body,i=R(n),a=r?[i].concat(i.visualViewport||[],Tn(n)?n:[]):n,o=t.concat(a);return r?o:o.concat(Dn(qt(a)))}function On(e){return Object.assign({},e,{left:e.x,top:e.y,right:e.x+e.width,bottom:e.y+e.height})}function kn(e,t){var n=Vt(e,!1,t===`fixed`);return n.top+=e.clientTop,n.left+=e.clientLeft,n.bottom=n.top+e.clientHeight,n.right=n.left+e.clientWidth,n.width=e.clientWidth,n.height=e.clientHeight,n.x=n.left,n.y=n.top,n}function An(e,t,n){return t===`viewport`?On(Cn(e,n)):At(t)?kn(t,n):On(wn(Kt(e)))}function jn(e){var t=Dn(qt(e)),n=[`absolute`,`fixed`].indexOf(Wt(e).position)>=0&&z(e)?Xt(e):e;return At(n)?t.filter(function(e){return At(e)&&Ut(e,n)&&kt(e)!==`body`}):[]}function Mn(e,t,n,r){var i=t===`clippingParents`?jn(e):[].concat(t),a=[].concat(i,[n]),o=a[0],s=a.reduce(function(t,n){var i=An(e,n,r);return t.top=It(i.top,t.top),t.right=Lt(i.right,t.right),t.bottom=Lt(i.bottom,t.bottom),t.left=It(i.left,t.left),t},An(e,o,r));return s.width=s.right-s.left,s.height=s.bottom-s.top,s.x=s.left,s.y=s.top,s}function Nn(e){var t=e.reference,n=e.element,r=e.placement,i=r?Ft(r):null,a=r?cn(r):null,o=t.x+t.width/2-n.width/2,s=t.y+t.height/2-n.height/2,c;switch(i){case`top`:c={x:o,y:t.y-n.height};break;case gt:c={x:o,y:t.y+t.height};break;case _t:c={x:t.x+t.width,y:s};break;case vt:c={x:t.x-n.width,y:s};break;default:c={x:t.x,y:t.y}}var l=i?Zt(i):null;if(l!=null){var u=l===`y`?`height`:`width`;switch(a){case xt:c[l]=c[l]-(t[u]/2-n[u]/2);break;case`end`:c[l]=c[l]+(t[u]/2-n[u]/2)}}return c}function Pn(e,t){t===void 0&&(t={});var n=t,r=n.placement,i=r===void 0?e.placement:r,a=n.strategy,o=a===void 0?e.strategy:a,s=n.boundary,c=s===void 0?St:s,l=n.rootBoundary,u=l===void 0?Ct:l,d=n.elementContext,f=d===void 0?wt:d,p=n.altBoundary,m=p!==void 0&&p,h=n.padding,g=h===void 0?0:h,_=tn(typeof g==`number`?nn(g,bt):g),v=f===`popper`?Tt:wt,y=e.rects.popper,b=e.elements[m?v:f],x=Mn(At(b)?b:b.contextElement||Kt(e.elements.popper),c,u,o),S=Vt(e.elements.reference),C=Nn({reference:S,element:y,strategy:`absolute`,placement:i}),w=On(Object.assign({},y,C)),T=f===`popper`?w:S,E={top:x.top-T.top+_.top,bottom:T.bottom-x.bottom+_.bottom,left:x.left-T.left+_.left,right:T.right-x.right+_.right},D=e.modifiersData.offset;if(f===`popper`&&D){var O=D[i];Object.keys(E).forEach(function(e){var t=[`right`,`bottom`].indexOf(e)>=0?1:-1,n=[`top`,`bottom`].indexOf(e)>=0?`y`:`x`;E[e]+=O[n]*t})}return E}function Fn(e,t){t===void 0&&(t={});var n=t,r=n.placement,i=n.boundary,a=n.rootBoundary,o=n.padding,s=n.flipVariations,c=n.allowedAutoPlacements,l=c===void 0?Dt:c,u=cn(r),d=u?s?Et:Et.filter(function(e){return cn(e)===u}):bt,f=d.filter(function(e){return l.indexOf(e)>=0});f.length===0&&(f=d);var p=f.reduce(function(t,n){return t[n]=Pn(e,{placement:n,boundary:i,rootBoundary:a,padding:o})[Ft(n)],t},{});return Object.keys(p).sort(function(e,t){return p[e]-p[t]})}function In(e){if(Ft(e)===`auto`)return[];var t=vn(e);return[bn(e),t,bn(t)]}function Ln(e){var t=e.state,n=e.options,r=e.name;if(!t.modifiersData[r]._skip){for(var i=n.mainAxis,a=i===void 0||i,o=n.altAxis,s=o===void 0||o,c=n.fallbackPlacements,l=n.padding,u=n.boundary,d=n.rootBoundary,f=n.altBoundary,p=n.flipVariations,m=p===void 0||p,h=n.allowedAutoPlacements,g=t.options.placement,_=Ft(g)===g,v=c||(_||!m?[vn(g)]:In(g)),y=[g].concat(v).reduce(function(e,n){return e.concat(Ft(n)===`auto`?Fn(t,{placement:n,boundary:u,rootBoundary:d,padding:l,flipVariations:m,allowedAutoPlacements:h}):n)},[]),b=t.rects.reference,x=t.rects.popper,S=new Map,C=!0,w=y[0],T=0;T<y.length;T++){var E=y[T],D=Ft(E),O=cn(E)===xt,k=[`top`,gt].indexOf(D)>=0,ee=k?`width`:`height`,A=Pn(t,{placement:E,boundary:u,rootBoundary:d,altBoundary:f,padding:l}),j=k?O?_t:vt:O?gt:`top`;b[ee]>x[ee]&&(j=vn(j));var te=vn(j),M=[];if(a&&M.push(A[D]<=0),s&&M.push(A[j]<=0,A[te]<=0),M.every(function(e){return e})){w=E,C=!1;break}S.set(E,M)}if(C)for(var N=m?3:1,ne=function(e){var t=y.find(function(t){var n=S.get(t);if(n)return n.slice(0,e).every(function(e){return e})});if(t)return w=t,`break`},re=N;re>0&&ne(re)!==`break`;re--);t.placement!==w&&(t.modifiersData[r]._skip=!0,t.placement=w,t.reset=!0)}}var Rn={name:`flip`,enabled:!0,phase:`main`,fn:Ln,requiresIfExists:[`offset`],data:{_skip:!1}};function zn(e,t,n){return n===void 0&&(n={x:0,y:0}),{top:e.top-t.height-n.y,right:e.right-t.width+n.x,bottom:e.bottom-t.height+n.y,left:e.left-t.width-n.x}}function Bn(e){return[`top`,_t,gt,vt].some(function(t){return e[t]>=0})}function Vn(e){var t=e.state,n=e.name,r=t.rects.reference,i=t.rects.popper,a=t.modifiersData.preventOverflow,o=Pn(t,{elementContext:`reference`}),s=Pn(t,{altBoundary:!0}),c=zn(o,r),l=zn(s,i,a),u=Bn(c),d=Bn(l);t.modifiersData[n]={referenceClippingOffsets:c,popperEscapeOffsets:l,isReferenceHidden:u,hasPopperEscaped:d},t.attributes.popper=Object.assign({},t.attributes.popper,{"data-popper-reference-hidden":u,"data-popper-escaped":d})}var Hn={name:`hide`,enabled:!0,phase:`main`,requiresIfExists:[`preventOverflow`],fn:Vn};function Un(e,t,n){var r=Ft(e),i=[`left`,`top`].indexOf(r)>=0?-1:1,a=typeof n==`function`?n(Object.assign({},t,{placement:e})):n,o=a[0],s=a[1];return o||=0,s=(s||0)*i,[`left`,`right`].indexOf(r)>=0?{x:s,y:o}:{x:o,y:s}}function Wn(e){var t=e.state,n=e.options,r=e.name,i=n.offset,a=i===void 0?[0,0]:i,o=Dt.reduce(function(e,n){return e[n]=Un(n,t.rects,a),e},{}),s=o[t.placement],c=s.x,l=s.y;t.modifiersData.popperOffsets!=null&&(t.modifiersData.popperOffsets.x+=c,t.modifiersData.popperOffsets.y+=l),t.modifiersData[r]=o}var Gn={name:`offset`,enabled:!0,phase:`main`,requires:[`popperOffsets`],fn:Wn};function Kn(e){var t=e.state,n=e.name;t.modifiersData[n]=Nn({reference:t.rects.reference,element:t.rects.popper,strategy:`absolute`,placement:t.placement})}var qn={name:`popperOffsets`,enabled:!0,phase:`read`,fn:Kn,data:{}};function Jn(e){return e===`x`?`y`:`x`}function Yn(e){var t=e.state,n=e.options,r=e.name,i=n.mainAxis,a=i===void 0||i,o=n.altAxis,s=o!==void 0&&o,c=n.boundary,l=n.rootBoundary,u=n.altBoundary,d=n.padding,f=n.tether,p=f===void 0||f,m=n.tetherOffset,h=m===void 0?0:m,g=Pn(t,{boundary:c,rootBoundary:l,padding:d,altBoundary:u}),_=Ft(t.placement),v=cn(t.placement),y=!v,b=Zt(_),x=Jn(b),S=t.modifiersData.popperOffsets,C=t.rects.reference,w=t.rects.popper,T=typeof h==`function`?h(Object.assign({},t.rects,{placement:t.placement})):h,E=typeof T==`number`?{mainAxis:T,altAxis:T}:Object.assign({mainAxis:0,altAxis:0},T),D=t.modifiersData.offset?t.modifiersData.offset[t.placement]:null,O={x:0,y:0};if(S){if(a){var k=b===`y`?`top`:vt,ee=b===`y`?gt:_t,A=b===`y`?`height`:`width`,j=S[b],te=j+g[k],M=j-g[ee],N=p?-w[A]/2:0,ne=v===`start`?C[A]:w[A],re=v===`start`?-w[A]:-C[A],ie=t.elements.arrow,ae=p&&ie?Ht(ie):{width:0,height:0},oe=t.modifiersData[`arrow#persistent`]?t.modifiersData[`arrow#persistent`].padding:en(),se=oe[k],ce=oe[ee],le=Qt(0,C[A],ae[A]),ue=y?C[A]/2-N-le-se-E.mainAxis:ne-le-se-E.mainAxis,de=y?-C[A]/2+N+le+ce+E.mainAxis:re+le+ce+E.mainAxis,fe=t.elements.arrow&&Xt(t.elements.arrow),pe=fe?b===`y`?fe.clientTop||0:fe.clientLeft||0:0,me=D?.[b]??0,he=j+ue-me-pe,ge=j+de-me,_e=Qt(p?Lt(te,he):te,j,p?It(M,ge):M);S[b]=_e,O[b]=_e-j}if(s){var ve=b===`x`?`top`:vt,ye=b===`x`?gt:_t,P=S[x],F=x===`y`?`height`:`width`,be=P+g[ve],xe=P-g[ye],Se=[`top`,vt].indexOf(_)!==-1,Ce=D?.[x]??0,I=Se?be:P-C[F]-w[F]-Ce+E.altAxis,we=Se?P+C[F]+w[F]-Ce-E.altAxis:xe,Te=p&&Se?$t(I,P,we):Qt(p?I:be,P,p?we:xe);S[x]=Te,O[x]=Te-P}t.modifiersData[r]=O}}var Xn={name:`preventOverflow`,enabled:!0,phase:`main`,fn:Yn,requiresIfExists:[`offset`]};function Zn(e){return{scrollLeft:e.scrollLeft,scrollTop:e.scrollTop}}function Qn(e){return e===R(e)||!z(e)?xn(e):Zn(e)}function $n(e){var t=e.getBoundingClientRect(),n=Rt(t.width)/e.offsetWidth||1,r=Rt(t.height)/e.offsetHeight||1;return n!==1||r!==1}function er(e,t,n){n===void 0&&(n=!1);var r=z(t),i=z(t)&&$n(t),a=Kt(t),o=Vt(e,i,n),s={scrollLeft:0,scrollTop:0},c={x:0,y:0};return(r||!r&&!n)&&((kt(t)!==`body`||Tn(a))&&(s=Qn(t)),z(t)?(c=Vt(t,!0),c.x+=t.clientLeft,c.y+=t.clientTop):a&&(c.x=Sn(a))),{x:o.left+s.scrollLeft-c.x,y:o.top+s.scrollTop-c.y,width:o.width,height:o.height}}function tr(e){var t=new Map,n=new Set,r=[];e.forEach(function(e){t.set(e.name,e)});function i(e){n.add(e.name),[].concat(e.requires||[],e.requiresIfExists||[]).forEach(function(e){if(!n.has(e)){var r=t.get(e);r&&i(r)}}),r.push(e)}return e.forEach(function(e){n.has(e.name)||i(e)}),r}function nr(e){var t=tr(e);return Ot.reduce(function(e,n){return e.concat(t.filter(function(e){return e.phase===n}))},[])}function rr(e){var t;return function(){return t||=new Promise(function(n){Promise.resolve().then(function(){t=void 0,n(e())})}),t}}function ir(e){var t=e.reduce(function(e,t){var n=e[t.name];return e[t.name]=n?Object.assign({},n,t,{options:Object.assign({},n.options,t.options),data:Object.assign({},n.data,t.data)}):t,e},{});return Object.keys(t).map(function(e){return t[e]})}var ar={placement:`bottom`,modifiers:[],strategy:`absolute`};function or(){return![...arguments].some(function(e){return!(e&&typeof e.getBoundingClientRect==`function`)})}function sr(e){e===void 0&&(e={});var t=e,n=t.defaultModifiers,r=n===void 0?[]:n,i=t.defaultOptions,a=i===void 0?ar:i;return function(e,t,n){n===void 0&&(n=a);var i={placement:`bottom`,orderedModifiers:[],options:Object.assign({},ar,a),modifiersData:{},elements:{reference:e,popper:t},attributes:{},styles:{}},o=[],s=!1,c={state:i,setOptions:function(n){var o=typeof n==`function`?n(i.options):n;u(),i.options=Object.assign({},a,i.options,o),i.scrollParents={reference:At(e)?Dn(e):e.contextElement?Dn(e.contextElement):[],popper:Dn(t)};var s=nr(ir([].concat(r,i.options.modifiers)));return i.orderedModifiers=s.filter(function(e){return e.enabled}),l(),c.update()},forceUpdate:function(){if(!s){var e=i.elements,t=e.reference,n=e.popper;if(or(t,n)){i.rects={reference:er(t,Xt(n),i.options.strategy===`fixed`),popper:Ht(n)},i.reset=!1,i.placement=i.options.placement,i.orderedModifiers.forEach(function(e){return i.modifiersData[e.name]=Object.assign({},e.data)});for(var r=0;r<i.orderedModifiers.length;r++)if(i.reset===!0)i.reset=!1,r=-1;else{var a=i.orderedModifiers[r],o=a.fn,l=a.options,u=l===void 0?{}:l,d=a.name;typeof o==`function`&&(i=o({state:i,options:u,name:d,instance:c})||i)}}}},update:rr(function(){return new Promise(function(e){c.forceUpdate(),e(i)})}),destroy:function(){u(),s=!0}};if(!or(e,t))return c;c.setOptions(n).then(function(e){!s&&n.onFirstUpdate&&n.onFirstUpdate(e)});function l(){i.orderedModifiers.forEach(function(e){var t=e.name,n=e.options,r=n===void 0?{}:n,a=e.effect;if(typeof a==`function`){var s=a({state:i,name:t,instance:c,options:r});o.push(s||function(){})}})}function u(){o.forEach(function(e){return e()}),o=[]}return c}}var cr=sr({defaultModifiers:[gn,qn,pn,Pt,Gn,Rn,Xn,sn,Hn]}),lr=a`
  :host {
    display: contents;
    position: relative;
  }

  :host([hidden]) {
    display: none;
  }

  /* With no box of its own, the popover can't take a button group's overlap,
     so its invoker does. A craft-button invoker takes it itself, along with
     its own flush margin, which a margin set here would replace. */
  ::slotted([slot='invoker']:not(craft-button)) {
    margin-inline-start: var(--c-button-group-overlap);
  }

  ::slotted(:not([slot='invoker'])) {
    --c-button-group-overlap: initial;
  }

  .popover-pane {
    border: 1px solid var(--c-color-neutral-border-quiet);
    border-radius: var(--c-radius-md);
    background-color: var(--c-surface-overlay);
    color: var(--c-text-default);
    box-shadow: var(--c-shadow-overlay);
    min-width: calc(180rem / 16);
    max-width: calc(320rem / 16);
    overflow: auto;
    scrollbar-width: thin;
    overscroll-behavior: contain;
    --_fitted-block-size: var(--_popover-available-block-size, 40vh);
    max-height: var(--popover-max-block-size, var(--_fitted-block-size));
  }

  .popover-pane:focus {
    outline: none;
  }

  /* The positioned element is the one given the invoker's width, so the pane has
     to stop sizing itself or it stays at its own 320px cap and the match does
     nothing visible. */
  :host([match-invoker-width]) .popover-pane {
    min-width: 0;
    max-width: none;
    width: 100%;
  }

  ::slotted([slot='content-body']) {
    padding: var(--c-spacing-md);
    display: grid;
    font-size: var(--c-text-base);
    font-weight: 400;
  }

  ::slotted([slot='content-footer']) {
    background-color: var(--c-color-neutral-fill-quiet);
    padding: var(--c-spacing-md);
    position: sticky;
    inset-block-end: 0;
    inset-inline-start: 0;
    inset-inline-end: 0;
  }
`,ur={name:`fitAvailableBlockSize`,enabled:!0,phase:`main`,requiresIfExists:[`offset`,`preventOverflow`,`flip`],fn:({state:e,instance:t})=>{let n=e.modifiersData.popperOffsets?.y??0,r=document.documentElement.clientHeight,i=e.placement.split(`-`)[0],a=Math.floor(i===`top`?n+e.rects.popper.height-16:i===`bottom`?r-16-n:r-32),o=e.elements.popper.style,s=`--_popover-available-block-size`,c=o.getPropertyValue(s),l=dr(e,i,r),u=e.elements.popper.querySelector(`.popover-pane`),d=!!u&&u.scrollHeight>u.clientHeight;r&&d&&l>a?c!==`${l}px`&&(o.setProperty(s,`${l}px`),t.update()):(!r||a<=0?o.removeProperty(s):o.setProperty(s,`${a}px`),o.getPropertyValue(s)!==c&&t.update())}};function dr(e,t,n){let r=e.rects.reference,i=e.modifiersData.popperOffsets?.y??0;if(t===`bottom`){let e=i-(r.y+r.height);return Math.floor(r.y-e-16)}if(t===`top`){let t=r.y-(i+e.rects.popper.height);return Math.floor(n-16-(r.y+r.height+t))}return 0}var fr={name:`matchReferenceWidth`,enabled:!0,phase:`main`,fn:({state:e,instance:t})=>{let n=e.elements.popper.style,r=n.minWidth;n.minWidth=`${e.rects.reference.width}px`,n.minWidth!==r&&t.update()}},pr=new WeakMap,B=new WeakMap,V=new WeakMap,mr=new WeakMap,hr=new WeakMap,gr=new WeakMap,_r=new WeakMap,vr=new WeakMap,yr=new WeakMap,br=new WeakMap,xr=new WeakMap,H=new WeakSet,Sr=new WeakMap,Cr=new WeakMap,wr=new WeakMap,Tr=new WeakMap,Er=new WeakMap,Dr=new WeakMap,Or=new WeakMap,kr=new WeakMap,Ar=new WeakMap,jr=new WeakMap,Mr=new WeakMap,Nr=new WeakMap,U=class extends u{constructor(){super(),_(this,H),this.open=!1,this.placement=`bottom-start`,this.distance=4,this.matchInvokerWidth=!1,this.withoutInvokerAria=!1,this.manual=!1,x(this,pr,null),x(this,B,null),x(this,V,null),x(this,mr,!1),x(this,hr,null),x(this,gr,!1),x(this,_r,!1),x(this,vr,!1),x(this,yr,!1),x(this,br,null),x(this,xr,e=>{this.open&&e.relatedTarget instanceof Node&&(Ze(e,this,this.invoker)||b(H,this,Fr).call(this,e.relatedTarget)||b(H,this,Pr).call(this)||b(H,this,Ur).call(this,!1))}),x(this,Sr,e=>{e.composedPath().includes(this)||v(xr,this).call(this,e)}),x(this,Cr,()=>{let e=v(B,this)?.node;this.manual||!e||e.disabled||e.getAttribute(`aria-disabled`)===`true`||b(H,this,Ur).call(this,!this.open)}),x(this,wr,!1),x(this,Tr,e=>{e.key===`Escape`&&(y(wr,this,e.defaultPrevented),this.open&&e.preventDefault())}),x(this,Er,e=>{e.key!==`Escape`||rt(e)||(v(wr,this)?(y(wr,this,!1),nt(e)):this.open&&(nt(e),b(H,this,Ur).call(this,!1)))}),x(this,Dr,e=>{e.stopPropagation(),b(H,this,Ur).call(this,!1)}),x(this,Or,()=>{y(vr,this,!0)}),x(this,kr,()=>{y(yr,this,!0)}),x(this,Ar,e=>{y(br,this,e);let t=e.composedPath(),n=v(B,this)?.node;!t.includes(this)&&!(n&&t.includes(n))&&at(e,this)}),x(this,jr,()=>{let e=b(H,this,Pr).call(this);setTimeout(()=>{v(vr,this)||v(yr,this)||e||b(H,this,Ur).call(this,!1),y(vr,this,!1),y(yr,this,!1),y(br,this,null)})}),x(this,Mr,()=>{setTimeout(()=>b(H,this,Ur).call(this,!1))}),x(this,Nr,()=>{v(_r,this)&&this._syncInvoker()}),this.addEventListener(`keydown`,v(Tr,this)),this.addEventListener(`focusout`,v(xr,this))}requestUpdate(e,t,n){super.requestUpdate(e,t,n),e===`open`&&ct(this)}get invoker(){if(this.anchor instanceof HTMLElement)return this.anchor;if(this.anchor?.contextElement instanceof HTMLElement)return this.anchor.contextElement;if(this.for){let e=this.getRootNode();return typeof e.getElementById==`function`?e.getElementById(this.for)??void 0:void 0}return Array.from(this.children).find(e=>e instanceof HTMLElement&&e.slot===`invoker`)}async show(){b(H,this,Ur).call(this,!0),await this.updateComplete}async hide(){b(H,this,Ur).call(this,!1),await this.updateComplete}reposition(){v(V,this)?.update()}async toggle(){await(this.open?this.hide():this.show())}_setupOverlay(){}_teardownOverlay(){}_overlayShown(){}_syncInvoker(){let e=this.invoker??null;e===v(B,this)?.node?b(H,this,Hr).call(this):(b(H,this,Br).call(this),e&&(y(B,this,{node:e,ariaExpanded:e.getAttribute(`aria-expanded`),ownsAria:!1}),e.addEventListener(`click`,v(Cr,this)),e.addEventListener(`keyup`,v(Er,this)),e.addEventListener(`focusout`,v(Sr,this)),v(mr,this)&&b(H,this,Wr).call(this,e),b(H,this,Hr).call(this)));let t=Ir.call(b(H,this));t?v(mr,this)?v(V,this)?.state.elements.reference!==t&&b(H,this,Yr).call(this):v(gr,this)&&this.open&&b(H,this,Zr).call(this):v(mr,this)&&(b(H,this,Qr).call(this),y(gr,this,!0))}render(){return i`
      <slot name="invoker" @slotchange=${v(Nr,this)}></slot>
      <slot name="backdrop"></slot>
      <!--
        Popper looks for the pane's containing block up its ancestors, and the
        shadow root ends that search. Nesting the positioned element below the
        layer keeps the search from leaving through the host and landing on a
        transformed ancestor the top layer has already escaped.
      -->
      <div
        class="overlay-layer"
        role="none"
        popover=${ut?`manual`:s}
      >
        <div class="overlay-position">
          <!-- focusable, so pressing its text doesn't hand focus to a focusable ancestor outside it -->
          <div
            class="popover-pane"
            part="popup"
            tabindex="-1"
            @keyup=${v(Er,this)}
            @close-overlay=${v(Dr,this)}
          >
            <slot name="content">
              <slot name="content-body"></slot>
              <slot name="content-footer"></slot>
            </slot>
          </div>
        </div>
      </div>
    `}connectedCallback(){b(H,this,ti).call(this),super.connectedCallback(),this.hasUpdated&&!v(_r,this)&&b(H,this,ei).call(this)}disconnectedCallback(){super.disconnectedCallback(),b(H,this,Qr).call(this,{restoreFocus:!1}),this.updateComplete.then(()=>{this.isConnected?(this._syncInvoker(),this.open&&b(H,this,Zr).call(this)):(this.open&&Xe(),b(H,this,Br).call(this),this._teardownOverlay(),y(_r,this,!1))})}firstUpdated(e){super.firstUpdated(e),b(H,this,ei).call(this)}updated(e){super.updated(e),v(_r,this)&&((e.has(`for`)||e.has(`anchor`))&&this._syncInvoker(),e.has(`withoutInvokerAria`)&&b(H,this,Hr).call(this),e.has(`open`)&&e.get(`open`)!==void 0&&(this.open?b(H,this,Zr).call(this):b(H,this,Qr).call(this)),v(V,this)&&(e.has(`placement`)||e.has(`distance`)||e.has(`matchInvokerWidth`))&&(b(H,this,Jr).call(this),v(V,this).setOptions(b(H,this,qr).call(this))))}};function Pr(){return v(br,this)!==null&&ot(v(br,this),this)}function Fr(e){if(!(e instanceof Element))return!1;let t=e.getRootNode();return(e.getAttribute(`aria-controls`)??``).split(/\s+/).filter(Boolean).some(e=>{let n=t.getElementById(e);return n!==null&&this.contains(n)})}function Ir(){return this.anchor??this.invoker}function Lr(){return this.shadowRoot?.querySelector(`.overlay-layer`)??null}function Rr(){return this.shadowRoot?.querySelector(`.overlay-position`)??null}function zr(){return this.shadowRoot?.querySelector(`.popover-pane`)??null}function Br(){if(!v(B,this))return;let{node:e,ariaExpanded:t,ownsAria:n}=v(B,this);e.removeEventListener(`click`,v(Cr,this)),e.removeEventListener(`keyup`,v(Er,this)),e.removeEventListener(`focusout`,v(Sr,this)),b(H,this,Gr).call(this,e),n&&b(H,this,Vr).call(this,e,`aria-expanded`,t),y(B,this,null)}function Vr(e,t,n){n===null?e.removeAttribute(t):e.setAttribute(t,n)}function Hr(){if(!v(B,this))return;let e=v(B,this);this.withoutInvokerAria?e.ownsAria&&=(b(H,this,Vr).call(this,e.node,`aria-expanded`,e.ariaExpanded),!1):(e.node.setAttribute(`aria-expanded`,String(v(mr,this))),e.ownsAria=!0)}function Ur(e){if(e===this.open)return;let t=new CustomEvent(e?`craft-before-show`:`craft-before-hide`,{cancelable:!0});this.dispatchEvent(t),t.defaultPrevented||(this.open=e)}function Wr(e){e.addEventListener(`pointerdown`,v(Or,this),!0),e.addEventListener(`pointerup`,v(kr,this),!0)}function Gr(e){e.removeEventListener(`pointerdown`,v(Or,this),!0),e.removeEventListener(`pointerup`,v(kr,this),!0)}function Kr(){let e=this.getRootNode().activeElement;if(!e)return!1;let t=this.invoker;return t&&(t===e||t.contains(e))?!1:e===this||this.contains(e)}function qr(){return{strategy:`fixed`,placement:pt(this.placement,this),modifiers:[...mt(this.distance),ur,...this.matchInvokerWidth?[fr]:[]]}}function Jr(){let e=Rr.call(b(H,this)),t=Ir.call(b(H,this));e&&(this.matchInvokerWidth&&t?(e.style.minWidth=`${t.getBoundingClientRect().width}px`,e.style.width=`auto`):(e.style.removeProperty(`min-width`),e.style.removeProperty(`width`)))}function Yr(){let e=Rr.call(b(H,this)),t=Ir.call(b(H,this));v(V,this)?.destroy(),y(V,this,null),e&&(b(H,this,Jr).call(this),t&&(y(V,this,cr(t,e,b(H,this,qr).call(this))),v(V,this).forceUpdate()))}function Xr(){v(hr,this)?.disconnect();let e=[...zr.call(b(H,this))?.querySelectorAll(`slot`)??[]].flatMap(e=>e.assignedElements({flatten:!0}));if(!e.length||typeof ResizeObserver>`u`)y(hr,this,null);else{y(hr,this,new ResizeObserver(()=>{v(V,this)?.update()}));for(let t of e)v(hr,this).observe(t)}}function Zr(){let e=Lr.call(b(H,this)),t=Rr.call(b(H,this));e&&t&&!v(mr,this)&&this.isConnected&&(y(gr,this,!Ir.call(b(H,this))),v(gr,this)||(dt(e),y(mr,this,!0),b(H,this,Hr).call(this),b(H,this,Yr).call(this),b(H,this,Xr).call(this),b(H,this,Wr).call(this,t),v(B,this)&&b(H,this,Wr).call(this,v(B,this).node),document.documentElement.addEventListener(`pointerdown`,v(Ar,this),!0),document.documentElement.addEventListener(`pointerup`,v(jr,this),!0),window.addEventListener(`blur`,v(Mr,this)),this._overlayShown()))}function Qr({restoreFocus:e=!0}={}){let t=Lr.call(b(H,this)),n=Rr.call(b(H,this));if(!t||!n||!v(mr,this))return;let r=e&&b(H,this,Kr).call(this);Xe(),ft(t),v(hr,this)?.disconnect(),y(hr,this,null),v(V,this)?.destroy(),y(V,this,null),y(mr,this,!1),b(H,this,Hr).call(this),b(H,this,Gr).call(this,n),v(B,this)&&b(H,this,Gr).call(this,v(B,this).node),document.documentElement.removeEventListener(`pointerdown`,v(Ar,this),!0),document.documentElement.removeEventListener(`pointerup`,v(jr,this),!0),window.removeEventListener(`blur`,v(Mr,this)),y(vr,this,!1),y(yr,this,!1),y(br,this,null),r&&b(H,this,$r).call(this)}function $r(){if(E(document.activeElement)&&!b(H,this,Kr).call(this))return;let e=this.invoker;e?.focus(),e?.scrollIntoView({block:`nearest`})}function ei(){y(_r,this,!0),this._syncInvoker(),this._setupOverlay(),this.open&&b(H,this,Zr).call(this)}function ti(){if(v(pr,this)?.isConnected)return;let e=Array.from(this.childNodes).filter(e=>e instanceof Element?e.slot===``:e instanceof Text&&e.data.trim()!==``);if(!e.length)return;let t=document.createElement(`div`);t.slot=`content`,t.append(...e),this.append(t),y(pr,this,t)}U.styles=[A,ht,lr],n([c({type:Boolean,reflect:!0})],U.prototype,`open`,void 0),n([c({reflect:!0})],U.prototype,`for`,void 0),n([c({attribute:!1})],U.prototype,`anchor`,void 0),n([c({reflect:!0})],U.prototype,`placement`,void 0),n([c({type:Number})],U.prototype,`distance`,void 0),n([c({attribute:`match-invoker-width`,type:Boolean,reflect:!0})],U.prototype,`matchInvokerWidth`,void 0),n([c({type:Boolean,attribute:`without-invoker-aria`,reflect:!0})],U.prototype,`withoutInvokerAria`,void 0),n([c({type:Boolean,reflect:!0})],U.prototype,`manual`,void 0),customElements.get(`craft-popover`)||customElements.define(`craft-popover`,U);var ni=a`
  --_input-border-width: var(
    --c-input-border-width,
    var(--c-form-control-border-width)
  );
  --_input-start-start-radius: var(--c-input-radius, var(--c-radius-sm));
  --_input-start-end-radius: var(--c-input-radius, var(--c-radius-sm));
  --_input-end-start-radius: var(--c-input-radius, var(--c-radius-sm));
  --_input-end-end-radius: var(--c-input-radius, var(--c-radius-sm));
  border-width: var(--_input-border-width);
  border-style: var(--c-input-border-style, var(--c-form-control-border-style));
  border-color: var(--c-input-border-color, var(--c-form-control-border-color));
  border-radius: var(--_input-start-start-radius) var(--_input-start-end-radius)
    var(--_input-end-end-radius) var(--_input-end-start-radius);
  background-color: var(--c-input-fill, var(--c-form-control-fill));
  box-shadow: var(--c-input-shadow);
  box-sizing: border-box;
  min-height: var(--c-input-height, var(--c-size-control-md));
`,ri=a`
  font: inherit;
  color: var(--c-input-text, var(--c-text-default));
  position: relative;
  padding-block: 0;
  width: 100%;
  flex: 1 1 auto;

  /* Detect mobile devices and up the font size of inputs to avoid zoom on focus */
  @media (pointer: none), (pointer: coarse) {
    font-size: 1rem;
  }
`;a`
  ${ni}
  ${ri}
`;var ii=a`
  ${ni}
  width: 100%;
  height: 100%;
  appearance: none;
  padding-inline: var(--c-input-spacing-inline)
    calc(var(--c-input-spacing-inline) * 1.5 + 1em);
`,ai=a`
  :host([invalid]) {
    color: var(--c-color-danger-on-normal);

    ::slotted([slot='input']) {
      border-color: var(--c-color-danger-border-loud);
    }
  }

  ::slotted(label) {
    line-height: 1;
    font-weight: var(--c-field-label-font-weight, 600);
    font-size: var(--c-field-label-font-size, var(--text-sm));
  }

  /* The label and help text only render when there's something to show
     (see FormControl and craft-field), so the spacing can be unconditional. */
  .form-field__label {
    margin-block-end: var(
      --c-field-label-margin-block-end,
      var(--c-spacing-sm)
    );

    &:has(+ .form-field__help-text) {
      margin-block-end: 0;
    }
  }

  .form-field__help-text {
    display: block;
    margin-block-end: var(--c-spacing-sm);
    font-size: 1em;
    color: var(--c-text-quiet);
  }

  .form-field__group-two .form-field__help-text {
    margin-block: var(--c-spacing-xs, 0.3125rem) 0;
  }

  /* Tip/warning notices (see FormControl) */
  .field-notice {
    --c-callout-icon-padding-inline: 0;
    --c-callout-text-padding-inline: var(--c-spacing-sm) 0;
    padding: 0;
    margin-block-start: var(--c-spacing-xs, 0.25rem);
  }

  ::slotted([slot='after']) {
    margin-block-start: var(--c-spacing-sm);
  }
`,oi=a`
  ${ai}

  :host {
    --_control-height: var(--c-input-height, var(--c-size-control-md));
  }

  :host([size~='small']) {
    --_control-height: var(--c-input-height, var(--c-size-control-sm));
  }

  :host([size~='large']) {
    --_control-height: var(--c-input-height, var(--c-size-control-lg));
    --_spacing-block: var(--c-textarea-spacing-block, var(--c-spacing-lg));
  }

  :host([size~='large']) .input-group__input,
  :host([size~='large']) .input-group__input ::slotted([slot='input']) {
    font-size: var(--c-text-md);
  }

  :host([size~='large']) ::slotted([slot='input']) {
    line-height: 1.375;
    padding-block: var(--_spacing-block);
    padding-inline: var(--c-spacing-lg);
  }

  :host([monospace]) .input-group__container {
    font-family: var(--c-font-mono);
    font-size: 0.9em;
  }

  ::slotted([slot='input']) {
    font: inherit;
    padding-block: 0;
    border: none;
    border-radius: var(--c-input-radius, var(--c-radius-sm));
    appearance: none;
    padding-inline: var(--c-input-spacing-inline);
    background-color: transparent;
    width: 100%;
  }

  .input-group__container {
    ${ri}
  }

  .input-group__prefix,
  .input-group__suffix {
    padding-inline: var(--c-input-spacing-inline);
    display: grid;
    place-items: center;
    border: var(--c-input-border-width) var(--c-input-border-style)
      var(--c-input-border-color, var(--c-form-control-border-color));
    border-radius: var(--c-input-radius, var(--c-radius-sm));
  }

  .input-group__prefix {
    border-inline-end: 0;
    border-end-end-radius: 0;
    border-start-end-radius: 0;
  }

  .input-group__suffix {
    border-inline-start: 0;
    border-start-start-radius: 0;
    border-end-start-radius: 0;
  }

  /*
    A button suffix fills its segment, as craft-input-date-time's clear button
    does, with its focus ring inside it. The segment clips the button's fill
    to its rounded corners.
  */
  .input-group__suffix {
    overflow: clip;
  }

  :host(:not([inline-suffix])) ::slotted(craft-button[slot='suffix']) {
    --c-focus-outline-offset: -2px;
    align-self: stretch;
    box-sizing: border-box;
    width: max(
      var(--c-size-control-sm),
      var(--_control-height) - var(--c-input-border-width) * 2
    );
    height: auto;
    min-height: 0;
    margin-inline: calc(var(--c-input-spacing-inline) * -1);
    border-radius: 0;
  }

  :host([inline-suffix]) .input-group__suffix {
    overflow: visible;
    padding-inline: 0
      calc((var(--_control-height) - var(--c-size-control-sm)) / 2);
  }

  :host([inline-suffix]) .input-group__container:has(.input-group__suffix) {
    border-radius: var(--c-input-radius, var(--c-radius-sm));
    box-shadow: var(--c-input-shadow);
  }

  :host([inline-suffix])
    .input-group__input:has(+ .input-group__suffix)
    ::slotted([slot='input']) {
    --c-focus-outline-width: 0px;
    border-inline-end: 0;
    box-shadow: none;
  }

  :host([inline-suffix][focused-visible])
    .input-group__container:has(.input-group__suffix) {
    outline: var(--c-focus-outline-width) var(--c-focus-outline-style)
      var(--c-color-focus-outline);
    outline-offset: var(--c-focus-outline-offset);
  }

  .input-group__prefix + .input-group__input ::slotted([slot='input']) {
    --_input-start-start-radius: 0;
    --_input-end-start-radius: 0;
  }

  .input-group__prefix + .input-group__input ::slotted([slot='input']),
  .input-group__input:has(+ .input-group__suffix) ::slotted([slot='input']) {
    --c-focus-outline-style: inset;
    --c-focus-outline-offset: -2px;
  }

  .input-group__input:has(+ .input-group__suffix) ::slotted([slot='input']) {
    --_input-end-end-radius: 0;
    --_input-start-end-radius: 0;
  }

  .input-group__prefix + .input-group__input {
    border-radius-start-start: 0;
    border-radius-start-end: 0;
  }

  :host([size~='small']) ::slotted([slot='input']) {
    --c-input-height: var(--c-size-control-sm);
    --c-input-spacing-inline: var(--c-spacing-sm);
  }

  :host([center]) ::slotted([slot='input']) {
    text-align: center;
  }

  ::slotted([slot='input']) {
    width: 100%;
  }
`,si={Solid:`solid`,OutlineFill:`outline-fill`,Fill:`fill`,Outline:`outline`,Plain:`plain`};Object.values(si);var ci=[`sm`,`md`,`lg`,`xl`];function li(e){if(e!=null&&e!==``){if(e===0||e===`0`||e===`none`)return`0`;if(ci.includes(e))return`var(--c-spacing-${e})`}}var ui=(e,{customProperty:t,defaultValue:r})=>{let i=Array.isArray(t)?t:[t];class a extends e{constructor(...e){super(...e),this.padding=r}get resolvedPadding(){return li(this.padding)}get paddingStyles(){let e=this.resolvedPadding;return e===void 0?{}:Object.fromEntries(i.map(t=>[t,e]))}}return n([c()],a.prototype,`padding`,void 0),a},di=new Set,fi=0;function pi(e){di.add(e),fi||=requestAnimationFrame(mi)}function mi(){fi=0;let e=Array.from(di);di.clear();let t=e.map(e=>e());for(let e of t)e?.()}var hi=`important`,gi=` !`+hi,_i=se(class extends ce{constructor(e){if(super(e),e.type!==oe.ATTRIBUTE||e.name!==`style`||e.strings?.length>2)throw Error("The `styleMap` directive must be used in the `style` attribute and must be the only part in the attribute.")}render(e){return Object.keys(e).reduce((t,n)=>{let r=e[n];return r==null?t:t+`${n=n.includes(`-`)?n:n.replace(/(?:^(webkit|moz|ms|o)|)(?=[A-Z])/g,`-$&`).toLowerCase()}:${r};`},``)}update(e,[t]){let{style:n}=e.element;if(this.ft===void 0)return this.ft=new Set(Object.keys(t)),this.render(t);for(let e of this.ft)t[e]??(this.ft.delete(e),e.includes(`-`)?n.removeProperty(e):n[e]=null);for(let e in t){let r=t[e];if(r!=null){this.ft.add(e);let t=typeof r==`string`&&r.endsWith(gi);e.includes(`-`)||t?n.setProperty(e,t?r.slice(0,-11):r,t?hi:``):n[e]=r}}return l}}),vi=a`
  :host {
    display: contents;
    /* Padding is in em so it scales with the callout's text. Each value is
       its spacing token at base text size (14px). The block padding is taller
       than the gap between wrapped lines, so text doesn't crowd the border. */
    --_callout-default-padding-block: calc(8em / 14);
    --_callout-default-padding-inline: calc(4em / 14);
    --_callout-default-inner-padding-inline: calc(4em / 14);
  }

  /* The pill's line height sets its height, so it needs no block padding. */
  :host([inline]) {
    --_callout-default-padding-block: 0;
    --_callout-default-padding-inline: calc(2em / 14);
  }

  .callout {
    --_radius: var(--c-callout-radius, var(--c-radius-md));
    --_callout-padding-block: var(
      --c-callout-padding-block,
      var(--_callout-default-padding-block)
    );
    --_callout-padding-inline: var(
      --c-callout-padding-inline,
      var(--_callout-default-padding-inline)
    );
    display: flex;
    flex-wrap: wrap;
    align-items: start;
    row-gap: var(--c-spacing-sm);
    padding-block: var(--_callout-padding-block);
    padding-inline: var(--_callout-padding-inline);
    --c-border-current: var(--c-color-border-quiet);
    border: 1px solid var(--c-border-current);
    background-color: var(--c-surface-current);
    /* The display: contents host cannot take a grid span, so its rendered box does. */
    grid-column: 1 / -1;
  }

  .callout__body {
    display: flex;
    flex: 1 1 0;
    /* The icon sits on the first line of text, whatever its font and size, as
       a slotted heading's can differ from the callout's. */
    align-items: first baseline;
    align-self: center;
    min-inline-size: min(16rem, 100%);
  }

  .callout__text {
    display: grid;
    flex: 1;
    min-width: 0;
  }

  .callout--hide-icon .callout__icon {
    display: none;
  }

  .callout--small {
    font-size: var(--c-text-sm);
    column-gap: var(--c-spacing-xs);

    .callout__body {
      column-gap: var(--c-spacing-xs);
    }
  }

  .callout__title,
  .callout__description {
    padding-inline: var(
      --c-callout-text-padding-inline,
      var(--_callout-default-inner-padding-inline)
    );
    --c-link-decoration: underline;
    --c-link-decoration-hover: none;
  }

  .callout__title {
    display: flex;
    font-weight: bold;
  }

  .callout--dismissible {
    flex-wrap: nowrap;
    column-gap: var(--c-spacing-xs);
  }

  .callout__content {
    display: flex;
    flex: 1;
    flex-wrap: wrap;
    align-items: start;
    row-gap: var(--c-spacing-sm);
    min-width: 0;
  }

  /* One line tall, so the button centers on the first line of text however
     tall it is. */
  .callout__dismiss {
    display: flex;
    flex: none;
    align-items: center;
    block-size: 1lh;
  }

  /* An action can make the first row taller than a line, centering the text
     lower, so the button grows the same way to stay level with it. */
  .callout--has-action .callout__dismiss {
    block-size: auto;
    min-block-size: 1lh;
  }

  .callout__action {
    flex: 0 1 auto;
    min-width: 0;
    margin-inline-start: auto;
    /* Matches the block padding, so the action sits as far from the end edge
       as from the top and bottom. */
    margin-inline-end: max(
      0px,
      var(--_callout-padding-block) - var(--_callout-padding-inline)
    );
  }

  /* The icon shares a grid cell with a zero-width strut: one line of text in
     the first line's font, which the component copies onto it. The strut gives
     the column a baseline, which lines up with that first line, and the icon
     centers on the strut's line. */
  .callout__icon {
    display: grid;
    place-items: center;
    padding-inline: var(
      --c-callout-icon-padding-inline,
      var(--_callout-default-inner-padding-inline)
    );
  }

  .callout__strut,
  .callout__icon > slot {
    grid-area: 1 / 1;
  }

  .callout__icon > slot {
    display: flex;
  }

  :host([inline]) .callout {
    display: inline-flex;
    row-gap: 0;
    line-height: 1.25rem;
    font-size: 0.9em;
  }

  :host([inline]) .callout__icon {
    padding-inline: 0;
  }

  :host([rounded~='all']) .callout {
    border-radius: var(--_radius);
  }

  :host([rounded~='none']) .callout {
    border-radius: 0;
  }

  :host([rounded~='start']) .callout {
    border-start-start-radius: var(--_radius);
    border-start-end-radius: var(--_radius);
  }

  :host([rounded~='end']) .callout {
    border-end-start-radius: var(--_radius);
    border-end-end-radius: var(--_radius);
  }

  :host([appearance~='solid']) .callout {
    --c-text-link: var(--c-color-on-loud);
    /* Unmuted: blending a loud fill toward the surface would drop its text
       below AA contrast. */
    --c-surface-current: var(--c-color-fill-loud);
    color: var(--c-color-on-loud);
    --c-border-current: var(--c-color-border-loud);
  }

  :host([appearance~='fill']) .callout {
    --c-text-link: var(--c-color-on-normal);
    /* Borderless, but keeps the default color for content to draw with. */
    border-color: transparent;
    --c-surface-current: var(--c-color-fill-normal);
    color: var(--c-color-on-normal);
  }

  :host([appearance~='outline-fill']) .callout {
    --c-text-link: var(--c-color-on-normal);
    --c-surface-current: var(--c-color-fill-normal);
    color: var(--c-color-on-normal);
  }

  :host([appearance~='outline']) .callout {
    --c-text-link: var(--c-color-on-quiet);
    /* No fill of its own: the surface stands in as what's behind it. */
    --c-surface-current: var(--c-surface-default);
    background-color: transparent;
    color: var(--c-color-on-quiet);
  }

  :host([appearance~='plain']) .callout {
    --c-text-link: var(--c-color-on-quiet);
    --c-surface-current: var(--c-surface-default);
    background-color: transparent;
    border-color: transparent;
    color: var(--c-color-on-quiet);
  }
`,yi=class extends ui(u,{customProperty:[`--_callout-padding-block`,`--_callout-padding-inline`]}){constructor(...e){super(...e),this.variant=Pe.Neutral,this.appearance=si.OutlineFill,this.label=``,this.icon=null,this.hideIcon=!1,this.rounded=`all`,this.inline=!1,this.size=`auto`,this.resolvedIcon=null,this._lightDom=new te(this),this.syncFirstLineFont=()=>{let e=this.renderRoot.querySelector(`.callout__strut`);if(!e)return;let t=bi((this.renderRoot.querySelector(`slot[name="title"]`)??this.renderRoot.querySelector(`.callout__description slot`))?.assignedNodes({flatten:!0})??[]),n=t?.parentElement===this?t.assignedSlot:t?.parentElement,r=n?getComputedStyle(n):null,i=r?.fontFamily??``,a=r?.fontSize??``,o=r?.lineHeight??``;return()=>{e.style.fontFamily=i,e.style.fontSize=a,e.style.lineHeight=o}}}connectedCallback(){super.connectedCallback(),this._textObserver=new ResizeObserver(()=>pi(this.syncFirstLineFont)),this.updateComplete.then(()=>{let e=this.renderRoot.querySelector(`.callout__text`);e&&this._textObserver?.observe(e)})}disconnectedCallback(){super.disconnectedCallback(),this._textObserver?.disconnect(),this._textObserver=void 0}updated(){pi(this.syncFirstLineFont)}willUpdate(){this.resolvedIcon=this.icon??this.getDefaultIcon()}getDefaultIcon(){switch(this.variant){case Pe.Info:return`circle-info`;case Pe.Success:return`circle-check`;case Pe.Warning:return`circle-exclamation`;case Pe.Danger:return`triangle-exclamation`;default:return null}}render(){let e=this.label||M(this,`title`),t=!this.hideIcon&&(!!this.resolvedIcon||M(this,`icon`)),n=M(this,`dismiss`),r=M(this,`action`),a=i`
      <div class="callout__body">
        ${t?i`<span class="callout__icon">
                <span class="callout__strut" aria-hidden="true">&#8203;</span>
                <slot name="icon">
                  ${this.resolvedIcon?i`<craft-icon
                          name="${this.resolvedIcon}"
                        ></craft-icon>`:s}
                </slot>
              </span>`:s}
        <div class="callout__text">
          ${e?i`<div class="callout__title">
                  <slot name="title">${this.label}</slot>
                </div>`:s}

          <div class="callout__description">
            <slot></slot>
          </div>
        </div>
      </div>

      ${r?i`<div class="callout__action"><slot name="action"></slot></div>`:s}
    `;return i`
      <div
        part="base"
        data-variant="${this.variant}"
        style="${_i(this.paddingStyles)}"
        class="${I({callout:!0,"callout--hide-icon":!t,"callout--small":this.size===`small`,"callout--dismissible":n,"callout--has-action":r})}"
      >
        ${n?i`<div class="callout__content">${a}</div>
                <div class="callout__dismiss">
                  <slot name="dismiss"></slot>
                </div>`:a}
      </div>
    `}};yi.styles=[j,vi],n([c({reflect:!0})],yi.prototype,`variant`,void 0),n([c({reflect:!0})],yi.prototype,`appearance`,void 0),n([c()],yi.prototype,`label`,void 0),n([c()],yi.prototype,`icon`,void 0),n([c({type:Boolean,attribute:`hide-icon`})],yi.prototype,`hideIcon`,void 0),n([c({reflect:!0})],yi.prototype,`rounded`,void 0),n([c({reflect:!0,type:Boolean})],yi.prototype,`inline`,void 0),n([c()],yi.prototype,`size`,void 0),n([d()],yi.prototype,`resolvedIcon`,void 0);function bi(e){for(let t of e)if(t instanceof Text){if(t.data.trim())return t}else if(t instanceof Element){let e=bi(t.childNodes);if(e)return e}return null}customElements.get(`craft-callout`)||customElements.define(`craft-callout`,yi);var xi=class e{constructor(e,...t){this.host=e,this.presence=[],this.handleMutations=()=>{let e=this.snapshot();e.some((e,t)=>e!==this.presence[t])&&(this.presence=e,this.host.requestUpdate())},this.slotNames=t,e.addController(this)}test(t){return t===e.DEFAULT_SLOT?this.hasDefaultSlot():this.hasNamedSlot(t)}hostConnected(){this.presence=this.snapshot(),this.observer??=new MutationObserver(this.handleMutations),this.observer.observe(this.host,{childList:!0,subtree:!0,attributes:!0,attributeFilter:[`slot`],characterData:this.slotNames.includes(e.DEFAULT_SLOT)})}hostDisconnected(){this.observer?.disconnect()}hasDefaultSlot(){return Array.from(this.host.childNodes).some(e=>e.nodeType===Node.TEXT_NODE?e.textContent.trim()!==``:e.nodeType===Node.ELEMENT_NODE&&!e.slot)}hasNamedSlot(e){return Array.from(this.host.children).some(t=>t.slot===e)}snapshot(){return this.slotNames.map(e=>this.test(e))}};xi.DEFAULT_SLOT=`[default]`;var Si=a`
  :host {
    display: block;
  }

  :host([hidden]) {
    display: none;
  }

  :host([disabled]),
  :host(:disabled) {
    pointer-events: none;
  }

  :host([disabled]) .form-field__label ::slotted(*),
  :host([disabled]) .form-field__help-text ::slotted(*),
  :host([disabled]) .input-group ::slotted([slot='input']),
  :host(:disabled) .form-field__label ::slotted(*),
  :host(:disabled) .form-field__help-text ::slotted(*),
  :host(:disabled) .input-group ::slotted([slot='input']) {
    color: var(--c-status-disabled-text);
  }

  :host([label-sr-only]) .form-field__label {
    position: absolute;
    inset-block-start: 0;
    width: 1px;
    height: 1px;
    overflow: hidden;
    clip-path: inset(100%);
    clip: rect(1px, 1px, 1px, 1px);
    white-space: nowrap;
    border: 0;
    margin: 0;
    padding: 0;
  }

  .input-group__container {
    display: flex;
  }

  .input-group__input {
    flex: 1;
    display: flex;
  }

  .input-group__container > .input-group__input ::slotted(.form-control) {
    flex: 1 1 auto;
    margin: 0;
    font-size: 100%;
  }
`,Ci=[`prefix`,`suffix`,`before`,`after`],wi=[`tip`,`warning`],Ti={labelledBy:[`addToAriaLabelledBy`,`removeFromAriaLabelledBy`],describedBy:[`addToAriaDescribedBy`,`removeFromAriaDescribedBy`]},Ei=t=>{var a=new WeakMap,o=new WeakMap,l=new WeakMap,u=new WeakMap,d=new WeakMap,f=new WeakMap,p=new WeakMap,m=new WeakMap,h=new WeakMap,g=new WeakMap,S=new WeakMap,C=new WeakMap,w=new WeakMap,T=new WeakMap,E=new WeakMap,D=new WeakMap,O=new WeakMap,k=new WeakMap,ee=new WeakMap,A=new WeakSet,j=new WeakMap,te=new WeakMap;class M extends t{constructor(...e){super(...e),_(this,A),this.labelSrOnly=!1,this.readOnly=!1,this.disabled=!1,this.labelledBy=null,this.describedBy=null,x(this,a,void 0),x(this,o,void 0),this._inputId=qe(this.localName),x(this,l,[]),x(this,u,[]),x(this,d,void 0),x(this,f,new Map),x(this,p,new MutationObserver(e=>{e.some(e=>e.target===this||e.target.parentNode===this)&&(b(A,this,ue).call(this),b(A,this,le).call(this))})),x(this,m,new Map),x(this,h,new Set),x(this,g,new Map),x(this,S,!1),x(this,C,new xi(this,`prefix`,`suffix`)),x(this,w,!1),x(this,T,!1),x(this,E,new Set),x(this,D,!1),x(this,O,new MutationObserver(()=>b(A,this,ae).call(this))),x(this,k,!1),x(this,ee,{labelledBy:[],describedBy:[]}),x(this,j,e=>{this._feedbackNode?.setAttribute(`aria-live`,e.type===`focusin`?`polite`:`assertive`)}),x(this,te,e=>{e.defaultPrevented||this._onLabelClick()})}get label(){return v(a,this)??this._labelNode?.textContent??``}set label(e){let t=this.label;y(a,this,e===null?``:e),this.requestUpdate(`label`,t)}get helpText(){return v(o,this)??this._helpTextNode?.textContent??``}set helpText(e){let t=this.helpText;y(o,this,e===null?``:e),this.requestUpdate(`helpText`,t)}get slots(){return{label:()=>{let e=document.createElement(`label`);return e.textContent=this.label,e},"help-text":()=>{let e=document.createElement(`div`);return e.textContent=this.helpText,e}}}get _control(){return b(A,this,N).call(this,`input`)}get _labelNode(){return b(A,this,N).call(this,`label`)}get _helpTextNode(){return b(A,this,N).call(this,`help-text`)}get _feedbackNode(){return b(A,this,N).call(this,`feedback`)}connectedCallback(){super.connectedCallback(),b(A,this,se).call(this),this._enhanceLightDomA11y(),v(p,this).observe(this,{childList:!0,subtree:!0,attributeFilter:[`slot`]}),this._labelNode?.addEventListener(`click`,v(te,this)),this.addEventListener(`focusin`,v(j,this)),this.addEventListener(`focusout`,v(j,this)),b(A,this,ie).call(this),b(A,this,ae).call(this),b(A,this,oe).call(this,`labelledBy`),b(A,this,oe).call(this,`describedBy`)}disconnectedCallback(){super.disconnectedCallback(),v(O,this).disconnect(),y(k,this,!1),v(p,this).disconnect(),this._labelNode?.removeEventListener(`click`,v(te,this)),this.removeEventListener(`focusin`,v(j,this)),this.removeEventListener(`focusout`,v(j,this))}willUpdate(e){super.willUpdate(e),y(w,this,b(A,this,ne).call(this,this.label,`label`)),y(T,this,b(A,this,ne).call(this,this.helpText,`help-text`)),y(E,this,b(A,this,re).call(this))}updated(e){super.updated(e),b(A,this,ce).call(this),b(A,this,ie).call(this);for(let e of v(E,this)){let t=b(A,this,N).call(this,e);t&&this.renderRoot.querySelector(`slot[name="${e}"]`)&&this.addToAriaDescribedBy(t,{idPrefix:e})}for(let t of[`labelledBy`,`describedBy`])e.has(t)&&b(A,this,oe).call(this,t);e.has(`label`)&&v(a,this)!==void 0&&this._labelNode&&(this._labelNode.textContent=this.label),e.has(`helpText`)&&v(o,this)!==void 0&&this._helpTextNode&&(this._helpTextNode.textContent=this.helpText),this._reflectAriaReferences()}_onLabelClick(){this.disabled||this._control?.focus()}_enhanceLightDomA11y(){let{_control:e,_labelNode:t,_helpTextNode:n}=this;e?.classList.add(`form-control`),e&&(e.id||=this._inputId),t&&(t.setAttribute(`for`,e?.id??this._inputId),this.addToAriaLabelledBy(t,{idPrefix:`label`})),n&&this.addToAriaDescribedBy(n,{idPrefix:`help-text`}),b(A,this,ue).call(this),b(A,this,le).call(this)}addToAriaLabelledBy(e,{idPrefix:t=``}={}){e.id||=qe(`${t}-${this._inputId}`),v(l,this).includes(e)||(y(l,this,[...v(l,this),e]),this._reflectAriaReferences())}removeFromAriaLabelledBy(e){v(l,this).includes(e)&&(y(l,this,v(l,this).filter(t=>t!==e)),this._reflectAriaReferences())}addToAriaDescribedBy(e,{idPrefix:t=``}={}){e.id||=qe(`${t}-${this._inputId}`),v(u,this).includes(e)||(y(u,this,[...v(u,this),e]),this._reflectAriaReferences())}removeFromAriaDescribedBy(e){v(u,this).includes(e)&&(y(u,this,v(u,this).filter(t=>t!==e)),this._reflectAriaReferences())}_reflectAriaReferences(){let e=this._control;if(!e)return;let t=(t,n)=>{let r=n.map(e=>e.id),i=v(m,this).get(t)??[],a=new Set([...(e.getAttribute(t)??``).split(/\s+/).filter(e=>e&&!i.includes(e)),...r]);v(m,this).set(t,r),a.size?e.setAttribute(t,[...a].join(` `)):i.length&&e.removeAttribute(t)},n=e=>e!==this._labelNode&&e!==this._helpTextNode||e.textContent.trim()!==``||e.childElementCount>0;t(`aria-labelledby`,v(l,this).filter(n)),t(`aria-describedby`,v(u,this).filter(n))}render(){return i`
        <div class="form-field__group-one">${this._groupOneTemplate()}</div>
        <div class="form-field__group-two">${this._groupTwoTemplate()}</div>
      `}_groupOneTemplate(){return i`${this._labelTemplate()} ${this._helpTextTemplate()}`}_groupTwoTemplate(){return i`${this._inputGroupTemplate()} ${this._feedbackTemplate()}`}_labelTemplate(){return y(D,this,!0),v(w,this)?i`
        <div class="form-field__label">
          <slot name="label"></slot>
        </div>
      `:s}_helpTextTemplate(){return y(D,this,!0),v(T,this)?i`
        <small class="form-field__help-text">
          <slot name="help-text"></slot>
        </small>
      `:s}_inputGroupTemplate(){return i`
        <div class="input-group">
          ${this._inputGroupBeforeTemplate()}
          <div class="input-group__container">
            ${this._inputGroupPrefixTemplate()}
            ${this._inputGroupInputTemplate()}
            ${this._inputGroupSuffixTemplate()}
          </div>
          ${this._inputGroupAfterTemplate()}
        </div>
      `}_inputGroupBeforeTemplate(){return i`
        <div class="input-group__before">
          <slot name="before"></slot>
        </div>
      `}_inputGroupPrefixTemplate(){return v(C,this).test(`prefix`)?i`
            <div class="input-group__prefix">
              <slot name="prefix"></slot>
            </div>
          `:s}_inputGroupInputTemplate(){return i`
        <div class="input-group__input">
          <slot name="input"></slot>
        </div>
      `}_inputGroupSuffixTemplate(){return v(C,this).test(`suffix`)?i`
            <div class="input-group__suffix">
              <slot name="suffix"></slot>
            </div>
          `:s}_inputGroupAfterTemplate(){return i`
        <div class="input-group__after">
          <slot name="after"></slot>
        </div>
      `}_feedbackTemplate(){return i`
        ${this._noticeTemplate(`tip`)} ${this._noticeTemplate(`warning`)}
        <div class="form-field__feedback">
          <slot name="feedback"></slot>
        </div>
      `}_noticeTemplate(t){if(y(D,this,!0),!v(E,this).has(t))return s;let n=t===`tip`;return i`
        <craft-callout
          class="field-notice"
          variant=${n?`info`:`warning`}
          appearance="plain"
          padding="none"
        >
          <craft-visually-hidden>
            ${e(n?`Tip:`:`Warning:`)}
          </craft-visually-hidden>
          <slot name=${t}></slot>
        </craft-callout>
      `}}function N(e){return this.querySelector(`:scope > [slot="${e}"]`)??void 0}function ne(e,t){return e.trim()!==``||(b(A,this,N).call(this,t)?.childElementCount??0)>0}function re(){return new Set(wi.filter(e=>b(A,this,N).call(this,e)))}function ie(){v(D,this)&&!v(k,this)&&this.isConnected&&(y(k,this,!0),v(O,this).observe(this,{childList:!0,subtree:!0,characterData:!0,attributeFilter:[`slot`]}),b(A,this,ae).call(this))}function ae(){if(!v(D,this))return;let e=b(A,this,re).call(this);(b(A,this,ne).call(this,this.label,`label`)!==v(w,this)||b(A,this,ne).call(this,this.helpText,`help-text`)!==v(T,this)||e.size!==v(E,this).size||[...e].some(e=>!v(E,this).has(e)))&&this.requestUpdate()}function oe(e){let[t,n]=Ti[e],r=this.getRootNode();if(typeof r.getElementById!=`function`)return;let i=(this[e]??``).split(/\s+/).filter(Boolean).map(e=>r.getElementById(e)).filter(e=>e!==null);for(let t of v(ee,this)[e])i.includes(t)||this[n](t);for(let e of i)this[t](e);v(ee,this)[e]=i}function se(){if(v(S,this))return;y(S,this,!0);let e=this.slots;for(let t of Object.keys(e))b(A,this,N).call(this,t)&&v(h,this).add(t);for(let[t,n]of Object.entries(e)){if(v(h,this).has(t))continue;let e=n();if(e instanceof Node)e instanceof Element&&(e.slot=t),this.append(e);else if(e){let e=document.createComment(`slot:${t}`);this.append(e),v(g,this).set(t,e)}}b(A,this,ce).call(this)}function ce(){let e=this.slots;for(let[t,n]of v(g,this)){let i=e[t]?.();i&&!(i instanceof Node)&&r(i,this,{renderBefore:n,host:this})}}function le(){let e=new Map;for(let t of Ci){let n=b(A,this,N).call(this,t);n&&e.set(t,n)}let t=new Set(e.values());for(let e of v(f,this).values())t.has(e)||(this.removeFromAriaLabelledBy(e),this.removeFromAriaDescribedBy(e));for(let[t,n]of e)n.hasAttribute(`data-label`)&&this.addToAriaLabelledBy(n,{idPrefix:t}),n.hasAttribute(`data-description`)&&this.addToAriaDescribedBy(n,{idPrefix:t});y(f,this,e)}function ue(){let e=this._feedbackNode;e!==v(d,this)&&(v(d,this)&&this.removeFromAriaDescribedBy(v(d,this)),e&&this.addToAriaDescribedBy(e,{idPrefix:`feedback`}),y(d,this,e))}return M.styles=[Si],n([c()],M.prototype,`label`,null),n([c({attribute:`help-text`})],M.prototype,`helpText`,null),n([c({type:Boolean,attribute:`label-sr-only`,reflect:!0})],M.prototype,`labelSrOnly`,void 0),n([c({type:Boolean,attribute:`readonly`,reflect:!0})],M.prototype,`readOnly`,void 0),n([c({type:Boolean,reflect:!0})],M.prototype,`disabled`,void 0),n([c({attribute:`labelled-by`})],M.prototype,`labelledBy`,void 0),n([c({attribute:`described-by`})],M.prototype,`describedBy`,void 0),M},Di=e=>{var t=new WeakMap,r=new WeakMap,i=new WeakSet,a=new WeakMap,o=new WeakMap,s=new WeakMap,l=new WeakMap,u=new WeakMap;class d extends Ei(e){constructor(...e){super(...e),_(this,i),this.required=!1,this.autofocus=!1,this.invalid=!1,x(this,t,void 0),x(this,r,!1),x(this,a,void 0),x(this,o,()=>{this.requestUpdate(`value`)}),x(this,s,e=>{e.target===this._control?.form&&setTimeout(()=>{e.defaultPrevented||this.requestUpdate(`value`)})}),x(this,l,e=>{e.target===this._control&&this.toggleAttribute(`focused-visible`,this._control.matches(`:focus-visible`))}),x(this,u,e=>{e.target===this._control&&this.removeAttribute(`focused-visible`)})}get _control(){return super._control}get value(){let e=this._control;return e&&this.isConnected?e.value:v(t,this)??e?.value??``}set value(e){let n=this.value,r=this._control;!r||!this.isConnected?y(t,this,e):r.value!==e&&b(i,this,f).call(this,r,e),this.requestUpdate(`value`,n)}connectedCallback(){super.connectedCallback(),v(t,this)!==void 0&&this._control&&(this._control.value=v(t,this),y(t,this,void 0)),this.addEventListener(`input`,v(o,this)),this.addEventListener(`focusin`,v(l,this)),this.addEventListener(`focusout`,v(u,this)),y(a,this,this.getRootNode()),v(a,this).addEventListener(`reset`,v(s,this),!0)}disconnectedCallback(){super.disconnectedCallback(),this.removeEventListener(`input`,v(o,this)),this.removeEventListener(`focusin`,v(l,this)),this.removeEventListener(`focusout`,v(u,this)),v(a,this)?.removeEventListener(`reset`,v(s,this),!0),y(a,this,void 0)}focus(e){this._control?.focus(e)}blur(){this._control?.blur()}updated(e){super.updated(e),this._pushToControl(e)}_pushToControl(e){let t=this._control;if(!t)return;let n=!v(r,this);y(r,this,!0);let i=(t,r)=>e.has(t)&&(!n||r!==void 0&&r!==``&&r!==!1);i(`name`,this.name)&&(t.name=this.name??``),i(`placeholder`,this.placeholder)&&!(t instanceof HTMLSelectElement)&&(t.placeholder=this.placeholder??``),i(`autocomplete`,this.autocomplete)&&t.setAttribute(`autocomplete`,this.autocomplete??``),i(`required`,this.required)&&(this.required?t.setAttribute(`aria-required`,`true`):t.removeAttribute(`aria-required`)),i(`autofocus`,this.autofocus)&&(t.autofocus=this.autofocus),i(`disabled`,this.disabled)&&(t.disabled=this.disabled),i(`readOnly`,this.readOnly)&&!(t instanceof HTMLSelectElement)&&(t.readOnly=this.readOnly),i(`invalid`,this.invalid)&&(this.invalid?t.setAttribute(`aria-invalid`,`true`):t.removeAttribute(`aria-invalid`))}}function f(e,t){if(e.matches(`:focus`)&&!(e instanceof HTMLSelectElement)&&e.selectionStart!==null)try{let n=e.selectionStart;e.value=t,e.selectionStart=n,e.selectionEnd=n;return}catch{}e.value=t}return n([c({reflect:!0})],d.prototype,`name`,void 0),n([c()],d.prototype,`placeholder`,void 0),n([c()],d.prototype,`autocomplete`,void 0),n([c({type:Boolean})],d.prototype,`required`,void 0),n([c({type:Boolean})],d.prototype,`autofocus`,void 0),n([c({type:Boolean,reflect:!0})],d.prototype,`invalid`,void 0),n([c({attribute:!1})],d.prototype,`value`,null),d},Oi=a`
  .input-group__input:has(> .chars-left) {
    position: relative;
  }

  .input-group__input:has(> .chars-left) ::slotted([slot='input']) {
    padding-inline-end: calc(
      var(--c-input-spacing-inline) * 2 + var(--_chars-left-width)
    );
  }

  .chars-left {
    position: absolute;
    inset-inline-end: var(--c-input-spacing-inline);
    inset-block-end: 0;
    display: flex;
    align-items: center;
    block-size: var(--_control-height);
    color: var(--c-form-control-placeholder);
    font-variant-numeric: tabular-nums;
    pointer-events: none;
  }

  .chars-left[data-negative] {
    color: var(--c-color-danger-on-normal);
  }
`,ki=r=>{class a extends r{constructor(...e){super(...e),this.showCharsLeft=!1}_inputGroupInputTemplate(){let n=this.maxlength;if(!this.showCharsLeft||!n||n<0||this.disabled||this.readOnly)return super._inputGroupInputTemplate();let r=n-this.value.length;return i`
        <div
          class="input-group__input"
          style="--_chars-left-width: ${String(n).length+1}ch"
        >
          <slot name="input"></slot>
          <div class="chars-left" role="status" ?data-negative=${r<0}>
            <craft-visually-hidden>
              ${e(`Characters left: {chars, number}`,{chars:r})}
            </craft-visually-hidden>
            <span aria-hidden="true">${t(r)}</span>
          </div>
        </div>
      `}}return n([c({type:Boolean,reflect:!0,attribute:`show-chars-left`})],a.prototype,`showCharsLeft`,void 0),a},Ai=a`
  ::slotted(.form-control) {
    ${ni}
  }

  [slot='help-text'] {
    font-size: var(--c-text-base);
    color: var(--c-text-quiet);
  }

  :host([hidden-input]) .input-group__container {
    display: none;
  }

  /* A maxlength shrinks the control to the expected character width instead
     of spanning the column. The width attribute decouples the behaviors:
     width="full" spans despite a maxlength; width="auto" shrinks without
     one. */
  :host([maxlength]:not([width='full'])),
  :host([width='auto']) {
    width: fit-content;
    max-width: 100%;
  }

  :host([maxlength]:not([width='full'])) ::slotted([slot='input']),
  :host([width='auto']) ::slotted([slot='input']) {
    width: auto;
    min-width: 0;
    max-width: 100%;
  }

  /* Browsers ignore size on number inputs; the extra 1.5em fits the spin buttons. */
  :host([maxlength]:not([width='full'])[type='number'])
    ::slotted([slot='input']),
  :host([width='auto'][type='number']) ::slotted([slot='input']) {
    box-sizing: border-box;
    width: calc(
      var(--_input-size) * 1ch + 1.5em + 2 * var(--c-input-spacing-inline)
    );
  }

  /* Stop the input chrome from flexing back out to the available space. */
  :host([maxlength]:not([width='full'])) .input-group__container,
  :host([width='auto']) .input-group__container {
    flex: 0 1 auto;
    min-width: 0;
    max-width: 100%;
  }

  :host([maxlength]:not([width='full'])) .input-group__input,
  :host([width='auto']) .input-group__input {
    min-width: 0;
  }
`,W=class extends ki(Di(u)){constructor(...e){super(...e),this.size=`medium`,this.inputMode=``,this.autoCorrect=!0,this.autoCapitalize=!0,this.small=!1,this.center=!1,this.monospace=!1,this.inlineSuffix=!1,this.hiddenInput=!1}get slots(){return{...super.slots,input:()=>{let e=document.createElement(`input`),t=this.getAttribute(`value`);return e.type=this.type??`text`,this.syncNativeAttributes(e),t&&e.setAttribute(`value`,t),e}}}get _control(){return super._control}connectedCallback(){super.connectedCallback(),this.syncNativeAttributes()}_pushToControl(e){super._pushToControl(e),e.has(`type`)&&this.type&&this._control&&(this._control.type=this.type)}updated(e){super.updated(e),(e.has(`inputSize`)||e.has(`maxlength`)||e.has(`width`)||e.has(`min`)||e.has(`max`)||e.has(`step`)||e.has(`inputMode`)||e.has(`autoCorrect`)||e.has(`autoCapitalize`))&&this.syncNativeAttributes()}get maxlengthSize(){return this.maxlength&&this.maxlength>0&&this.width!==`full`?this.maxlength:void 0}syncNativeAttributes(e=this._control){let t={size:this.inputSize??this.maxlengthSize,maxlength:this.maxlength&&this.maxlength>0?this.maxlength:void 0,min:this.min,max:this.max,step:this.step,inputmode:this.inputMode,autocorrect:this.autoCorrect?void 0:`off`,autocapitalize:this.autoCapitalize?void 0:`none`};for(let[n,r]of Object.entries(t))r===void 0?e?.removeAttribute(n):e?.setAttribute(n,String(r));t.size===void 0?e?.style.removeProperty(`--_input-size`):e?.style.setProperty(`--_input-size`,String(t.size))}};W.styles=[Si,oi,Ai,Oi],n([c({reflect:!0})],W.prototype,`type`,void 0),n([c({type:Number,reflect:!0})],W.prototype,`maxlength`,void 0),n([c({type:String,reflect:!0})],W.prototype,`size`,void 0),n([c({type:Number,attribute:!1})],W.prototype,`inputSize`,void 0),n([c({attribute:!1})],W.prototype,`min`,void 0),n([c({attribute:!1})],W.prototype,`max`,void 0),n([c({attribute:!1})],W.prototype,`step`,void 0),n([c({attribute:!1})],W.prototype,`inputMode`,void 0),n([c({attribute:!1})],W.prototype,`autoCorrect`,void 0),n([c({attribute:!1})],W.prototype,`autoCapitalize`,void 0),n([c({reflect:!0,type:Boolean})],W.prototype,`small`,void 0),n([c({type:String,reflect:!0})],W.prototype,`width`,void 0),n([c({reflect:!0,type:Boolean})],W.prototype,`center`,void 0),n([c({reflect:!0,type:Boolean})],W.prototype,`monospace`,void 0),n([c({reflect:!0,type:Boolean,attribute:`inline-suffix`})],W.prototype,`inlineSuffix`,void 0),n([c({reflect:!0,type:Boolean,attribute:`hidden-input`})],W.prototype,`hiddenInput`,void 0),customElements.get(`craft-input`)||customElements.define(`craft-input`,W);var ji=a`
  @supports (text-box: trim-both cap alphabetic) {
    text-box: trim-both cap alphabetic;
    padding-block: calc((1lh - 1cap) / 2);
  }
`,Mi=a`
  :host {
    position: relative;
    display: inline-flex;
    box-sizing: border-box;
    vertical-align: middle;
    line-height: 24px;
    outline: none;
    user-select: none;
  }

  /* A minimum hit area around the button (WCAG 2.5.5). */
  :host::before {
    content: '';
    position: absolute;
    /* Physical on purpose: paired with the translate below to center it. */
    /* stylelint-disable liberty/use-logical-spec */
    top: 50%;
    left: 50%;
    /* stylelint-enable liberty/use-logical-spec */
    transform: translate(-50%, -50%);
    min-height: 44px;
    min-width: 44px;
    width: 100%;
    height: 100%;
  }

  :host([hidden]) {
    display: none;
  }

  :host([disabled]) {
    pointer-events: none;
  }

  /* Its own rule: a browser without :state() drops the whole selector list. */
  :host(:state(fieldset-disabled)) {
    pointer-events: none;
  }

  .button-content {
    display: flex;
    align-items: center;
    justify-content: center;
  }
`,Ni=a`
  :host {
    /* Necessary to use variables here to override the default active style specificity */
    --_active-background-color: hsl(
      from var(--c-color-fill-loud, var(--c-color-neutral-fill-normal)) h s
        calc(l - 10)
    );
    --_active-color: var(--c-color-on-loud);
    --_active-border-color: var(--c-color-border-loud);
    --_button-radius: var(--c-button-radius, var(--c-form-control-radius));
    --_focus-outline-color: transparent;
    --_padding-inline: var(
      --c-button-spacing-inline,
      var(--c-form-control-spacing-inline)
    );
    --_height: var(--c-button-height, var(--c-size-control-md));
    --_border-width: var(--c-button-border-width, 1px);
    /* How far the content sits from the button's edge, which is what flush
       takes back. */
    --_flush-inline: calc(var(--_padding-inline) + var(--_border-width));
    --_flush-block: max(0px, calc((var(--_height) - 1lh) / 2));
    cursor: pointer;
    font: inherit;
    display: inline-flex;
    justify-content: center;
    gap: var(--c-spacing-sm);
    align-items: center;
    /* Per-corner radius so a parent (e.g. craft-button-group) can square off
       individual corners via inherited custom properties — including on a
       button nested inside a slotted craft-action-menu, which ::slotted()
       cannot reach. Each corner falls back to the single --_button-radius. */
    border-start-start-radius: var(
      --c-button-radius-start-start,
      var(--_button-radius)
    );
    border-start-end-radius: var(
      --c-button-radius-start-end,
      var(--_button-radius)
    );
    border-end-start-radius: var(
      --c-button-radius-end-start,
      var(--_button-radius)
    );
    border-end-end-radius: var(
      --c-button-radius-end-end,
      var(--_button-radius)
    );
    padding-inline: var(--_padding-inline);
    padding-block: 0;
    width: auto;
    min-height: var(--_height);
    min-width: var(--c-button-width, var(--c-size-control-md));
    /* The min-width above replaces a flex item's automatic minimum, so without
       this the button would shrink past its nowrap label, like a native button
       never does. */
    flex-shrink: 0;
    white-space: nowrap;
    border-width: var(--_border-width);
    border-style: var(--c-button-border-style, solid);

    /* Colorable styles */
    color: var(--c-color-on-loud, var(--c-color-neutral-on-loud));
    border-color: var(
      --c-color-border-loud,
      var(--c-color-neutral-border-loud)
    );
    background-color: var(
      --c-color-fill-loud,
      var(--c-color-neutral-fill-loud)
    );
  }

  /*
  Color palette per variant.
  The single 'variant' axis picks both a palette and an appearance. Here we map
  the generic --c-color-* props to a palette; 'primary' uses accent, 'danger'
  uses danger, everything else uses neutral, and 'inherit' sets nothing so it
  adopts the parent's theme.
  */
  /*
    Neutral variants use the neutral palette by default. With [inherit] we skip
    this override so the ambient --c-color-* (set by a colorable ancestor) flows
    through instead. primary/danger set their palettes unconditionally below, so
    they are unaffected by [inherit].
  */
  :host([variant~='solid']:not([inherit])),
  :host([variant~='fill']:not([inherit])),
  :host([variant~='outline']:not([inherit])),
  :host([variant~='dashed']:not([inherit])),
  :host([variant~='plain']:not([inherit])),
  :host([variant~='link']:not([inherit])),
  :host([variant~='none']:not([inherit])) {
    --c-color-fill-loud: var(--c-color-neutral-fill-loud);
    --c-color-fill-normal: var(--c-color-neutral-fill-normal);
    --c-color-fill-quiet: var(--c-color-neutral-fill-quiet);
    --c-color-border-loud: var(--c-color-neutral-border-loud);
    --c-color-border-normal: var(--c-color-neutral-border-normal);
    --c-color-border-quiet: var(--c-color-neutral-border-quiet);
    --c-color-on-loud: var(--c-color-neutral-on-loud);
    --c-color-on-normal: var(--c-color-neutral-on-normal);
    --c-color-on-quiet: var(--c-color-neutral-on-quiet);
  }

  :host([variant~='primary']) {
    --c-color-fill-loud: var(--c-color-accent-fill-loud);
    --c-color-fill-normal: var(--c-color-accent-fill-normal);
    --c-color-fill-quiet: var(--c-color-accent-fill-quiet);
    --c-color-border-loud: var(--c-color-accent-border-loud);
    --c-color-border-normal: var(--c-color-accent-border-normal);
    --c-color-border-quiet: var(--c-color-accent-border-quiet);
    --c-color-on-loud: var(--c-color-accent-on-loud);
    --c-color-on-normal: var(--c-color-accent-on-normal);
    --c-color-on-quiet: var(--c-color-accent-on-quiet);
  }

  :host([variant~='danger-plain']),
  :host([variant~='danger']) {
    --c-color-fill-loud: var(--c-color-danger-fill-loud);
    --c-color-fill-normal: var(--c-color-danger-fill-normal);
    --c-color-fill-quiet: var(--c-color-danger-fill-quiet);
    --c-color-border-loud: var(--c-color-danger-border-loud);
    --c-color-border-normal: var(--c-color-danger-border-normal);
    --c-color-border-quiet: var(--c-color-danger-border-quiet);
    --c-color-on-loud: var(--c-color-danger-on-loud);
    --c-color-on-normal: var(--c-color-danger-on-normal);
    --c-color-on-quiet: var(--c-color-danger-on-quiet);
  }

  @media (hover: hover) {
    :host(:hover) {
      background-color: hsl(
        from var(--c-color-fill-loud, var(--c-button-default-fill)) h s
          calc(l - 5)
      );
      color: var(--c-color-on-loud);
    }
  }

  :host([disabled][focusable-when-disabled]) {
    pointer-events: auto;
    cursor: default;
  }

  :host(:focus:not([disabled])),
  :host(:focus-visible) {
    outline: var(--c-focus-outline-width) solid var(--_focus-outline-color);
    outline-offset: var(--c-focus-outline-offset);
  }

  :host(:focus-visible) {
    --_focus-outline-color: var(--c-color-focus-outline);
  }

  :host([variant~='plain']),
  :host([variant~='danger-plain']) {
    --c-focus-outline-offset: calc(var(--c-focus-outline-width) * -1);
  }

  :host(:not(:disabled):not(.loading):active),
  :host(.is-active:not(:disabled):not(.loading)) {
    color: var(--_active-color);
    background-color: var(--_active-background-color);
    box-shadow: inset 0 1px 3px
      color-mix(in oklab, var(--c-color-mix-active), transparent);
  }

  /* Selected state (e.g. inside a radio button-group): show the loud fill. */
  :host(:not(:disabled):not(.loading)[active]),
  :host(.is-active:not(:disabled):not(.loading)) {
    background-color: var(--c-color-fill-loud);
    color: var(--c-color-on-loud);
    border-color: var(--c-color-border-loud);
  }

  /*
  Sizes
   */
  :host([size~='zero']) {
    --_padding-inline: 0px;
    --_height: 0px;
    min-width: 0;
  }

  :host([size~='xsmall']) {
    --_padding-inline: var(--c-button-spacing-inline, var(--c-spacing-xs));
    --_height: var(--c-size-control-xs);
    min-width: var(--c-size-control-xs);
    font-size: 0.8em;
  }

  :host([size~='small']) {
    --_padding-inline: var(--c-button-spacing-inline, var(--c-spacing-sm));
    --_height: var(--c-size-control-sm);
    --c-icon-size: var(--c-size-icon-xs, calc(10rem / 16));
    min-width: var(--c-size-control-sm);
    font-size: 0.9em;
  }

  :host([size~='large']) {
    --_padding-inline: var(--c-button-spacing-inline, var(--c-spacing-lg));
    --_height: var(--c-size-control-lg);
    min-width: var(--c-size-control-lg);
  }

  /*
  Flush
   */
  /*
  A popover has no box of its own, so as its invoker, the button takes the
  button group's overlap the popover would have had, on top of any flush
  margin.
  */
  :host {
    --_group-overlap: 0px;
  }

  :host([slot='invoker']) {
    --_group-overlap: var(--c-button-group-overlap, 0px);
    margin-inline-start: var(--_group-overlap);
  }

  :host([variant~='plain'][flush='']),
  :host([variant~='danger-plain'][flush='']),
  :host([variant~='plain'][flush~='inline']),
  :host([variant~='danger-plain'][flush~='inline']),
  :host([variant~='plain'][flush~='inline-start']),
  :host([variant~='danger-plain'][flush~='inline-start']) {
    margin-inline-start: calc(
      var(--_flush-inline) * -1 + var(--_group-overlap)
    );
  }

  :host([variant~='plain'][flush='']),
  :host([variant~='danger-plain'][flush='']),
  :host([variant~='plain'][flush~='inline']),
  :host([variant~='danger-plain'][flush~='inline']),
  :host([variant~='plain'][flush~='inline-end']),
  :host([variant~='danger-plain'][flush~='inline-end']) {
    margin-inline-end: calc(var(--_flush-inline) * -1);
  }

  :host([variant~='plain'][flush='']),
  :host([variant~='danger-plain'][flush='']),
  :host([variant~='plain'][flush~='block']),
  :host([variant~='danger-plain'][flush~='block']),
  :host([variant~='plain'][flush~='block-start']),
  :host([variant~='danger-plain'][flush~='block-start']) {
    margin-block-start: calc(var(--_flush-block) * -1);
  }

  :host([variant~='plain'][flush='']),
  :host([variant~='danger-plain'][flush='']),
  :host([variant~='plain'][flush~='block']),
  :host([variant~='danger-plain'][flush~='block']),
  :host([variant~='plain'][flush~='block-end']),
  :host([variant~='danger-plain'][flush~='block-end']) {
    margin-block-end: calc(var(--_flush-block) * -1);
  }

  :host([loading]),
  :host([action-state='loading']) {
    position: relative;

    /* Hidden with opacity, not visibility, so the label stays in the button's
       accessible name. The live region adds "Loading" to it. */
    .button-content {
      opacity: 0;
    }

    /* Flex, so the spinner is no taller than its circle. As a block, it would
       set the circle on a line of text, with room below for descenders,
       which pushes it below the center. */
    craft-spinner {
      --size: 1.25em;
      display: flex;
      position: absolute;
      inset-block-start: calc(50% - var(--size) / 2);
      inset-inline-start: calc(50% - var(--size) / 2);
    }
  }

  /*
  Icon
   */
  :host([icon]:empty) {
    /* A square around the icon, which is 1.25 times as wide as it is tall (see craft-icon). */
    --_icon-size: var(--c-icon-size, var(--c-size-icon-sm, calc(12rem / 16)));
    --_padding-inline: 0px;
    --_flush-inline: max(
      0px,
      calc((var(--_height) - var(--_icon-size) * 1.25) / 2)
    );
    --_flush-block: max(0px, calc((var(--_height) - var(--_icon-size)) / 2));
    aspect-ratio: 1;
    padding-block: 0;
    flex-direction: column;
    justify-content: center;
    align-items: center;
    line-height: 1;
  }

  /* An xsmall button's own icon is half its height rather than an icon size
     token, so it sits a whole number of pixels inside the borders (3px in a
     16px button), which 1x screens would otherwise round off center. Keyed on
     the content rather than \`[icon]\`, which isn't there when \`icon\` is
     set as a property. */
  :host([size~='xsmall']) .button-content--icon-only craft-icon {
    --c-icon-size: calc(var(--_height) / 2);
  }

  /* The icon is 1.25em wide and 1em tall (see craft-icon). */
  :host([size~='xsmall'][icon]:empty) {
    --_flush-inline: calc(var(--_height) * 3 / 16);
    --_flush-block: calc(var(--_height) / 4);
  }

  /*
  Variants (appearance × palette)
   */

  /* Solid — primary, danger, and solid are filled with the loud color. */
  :host([variant~='primary']),
  :host([variant~='danger']),
  :host([variant~='solid']) {
    background-color: var(
      --c-color-fill-loud,
      var(--c-color-neutral-fill-loud)
    );
    border-color: transparent;
    color: var(--c-color-on-loud, var(--c-color-neutral-on-loud));
  }

  :host([variant~='primary']:hover),
  :host([variant~='danger']:hover),
  :host([variant~='solid']:hover),
  :host([variant~='primary'][slot='invoker'][aria-expanded='true']),
  :host([variant~='danger'][slot='invoker'][aria-expanded='true']),
  :host([variant~='solid'][slot='invoker'][aria-expanded='true']) {
    background-color: hsl(
      from var(--c-color-fill-loud, var(--c-color-neutral-fill-loud)) h s
        calc(l - 5)
    );
    color: var(--c-color-on-loud, var(--c-color-neutral-on-loud));
  }

  :host([variant~='primary']:active),
  :host([variant~='primary'][aria-pressed='true']),
  :host([variant~='danger']:active),
  :host([variant~='danger'][aria-pressed='true']),
  :host([variant~='solid']:active),
  :host([variant~='solid'][aria-pressed='true']) {
    --_active-background-color: hsl(
      from var(--c-color-fill-loud, var(--c-color-neutral-fill-loud)) h s
        calc(l - 10)
    );
    --_active-color: var(--c-color-on-loud, var(--c-color-neutral-on-loud));
  }

  /* Fill (default) — neutral quiet fill. */
  :host([variant~='fill']) {
    --c-fill-current: var(
      --c-color-fill-quiet,
      var(--c-color-neutral-fill-quiet)
    );
    border-color: color-mix(
      var(--c-fill-current) 90%,
      var(--c-color-border-loud, var(--c-color-neutral-border-loud))
    );
    background-color: var(--c-fill-current);
    color: var(--c-color-on-normal, var(--c-color-neutral-on-normal));
  }

  :host([variant~='fill']:hover),
  :host([variant~='fill'][slot='invoker'][aria-expanded='true']) {
    background-color: hsl(
      from var(--c-color-fill-quiet, var(--c-color-neutral-fill-quiet)) h s
        calc(l - 5)
    );
    color: var(--c-color-on-normal, var(--c-color-neutral-on-normal));
  }

  :host([variant~='fill']:active) {
    --_active-background-color: hsl(
      from var(--c-color-fill-quiet, var(--c-color-neutral-fill-quiet)) h s
        calc(l - 10)
    );
    --_active-color: var(--c-color-on-normal, var(--c-color-neutral-on-normal));
  }

  /* Outline, Dashed & Plain — transparent fill. */
  :host([variant~='outline']),
  :host([variant~='dashed']),
  :host([variant~='danger-plain']),
  :host([variant~='plain']) {
    background-color: transparent;
    color: var(--c-color-on-quiet);
  }

  :host([variant~='outline']:not(:disabled):not(.loading):hover),
  :host([variant~='dashed']:not(:disabled):not(.loading):hover),
  :host([variant~='danger-plain']:not(:disabled):not(.loading):hover),
  :host([variant~='plain']:not(:disabled):not(.loading):hover),
  /* A menu or popover's button keeps its hover state while it's open. */
  :host(
    :is(
        [variant~='outline'],
        [variant~='dashed'],
        [variant~='danger-plain'],
        [variant~='plain']
      )[slot='invoker'][aria-expanded='true']
  ) {
    background-color: color-mix(
      in oklab,
      var(--c-color-mix-hover),
      transparent
    );
    color: var(--c-color-on-quiet);
  }

  :host([variant~='outline']:not(:disabled):not(.loading):active),
  :host([variant~='dashed']:not(:disabled):not(.loading):active),
  :host([variant~='danger-plain']:not(:disabled):not(.loading):active),
  :host([variant~='plain']:not(:disabled):not(.loading):active) {
    --_active-background-color: color-mix(
      in oklab,
      var(--c-color-fill-quiet, var(--c-color-neutral-fill-quiet)),
      var(--c-color-mix-active)
    );
    --_active-color: var(--c-color-on-quiet, var(--c-color-neutral-on-quiet));
  }

  /* Outline & Dashed — visible border. */
  :host([variant~='outline']),
  :host([variant~='dashed']) {
    border-color: var(--c-color-border-loud);
  }

  :host(
    [variant~='outline']:not([variant~='primary']):not([variant~='danger']):not(
        [inherit]
      ):not([active]):not(.is-active)
  ),
  :host(
    [variant~='dashed']:not([variant~='primary']):not([variant~='danger']):not(
        [inherit]
      ):not([active]):not(.is-active)
  ) {
    border-color: var(--c-form-control-border-color);
    border-inline-start-color: var(
      --c-button-group-border-start-color,
      var(--c-form-control-border-color)
    );
    border-inline-end-color: var(
      --c-button-group-border-end-color,
      var(--c-form-control-border-color)
    );
  }

  :host([variant~='dashed']) {
    --c-button-border-style: dashed;
  }

  /* Plain — no border. */
  :host([variant~='danger-plain']),
  :host([variant~='plain']) {
    border-color: transparent;

    &::before {
      display: none;
    }
  }

  :host([variant~='link']) {
    --_link-color: var(--c-text-link);
    --_link-tint: var(--_link-color);
    font: inherit;
    min-width: auto;
    color: var(--_link-color);
    background-color: transparent;
    border-color: transparent;
    text-decoration-line: var(--c-link-decoration, none);
    margin-inline: calc(var(--_flush-inline) * -1);
    margin-block: calc(var(--_flush-block) * -1);

    &::before {
      /* No minimum-target sizer around a text link. */
      display: none;
    }
  }

  :host([variant~='link']:not([inherit])),
  :host([variant~='link'][inherit]) {
    --c-color-mix-hover: var(--_link-tint) 5%;
    --c-color-mix-active: var(--_link-tint) 12%;
    --c-color-fill-loud: color-mix(
      in srgb,
      var(--c-color-mix-active),
      transparent
    );
    --c-color-on-loud: var(--_link-color);
    --c-color-border-loud: transparent;
  }

  @media (hover: hover) {
    :host([variant~='link']:not(:disabled):not(.loading):hover) {
      color: var(--_link-color);
      background-color: color-mix(
        in srgb,
        var(--c-color-mix-hover),
        transparent
      );
    }
  }

  :host([variant~='link']:not(:disabled):not(.loading):active),
  :host([variant~='link'][active]:not(:disabled):not(.loading)),
  :host([variant~='link'].is-active:not(:disabled):not(.loading)),
  :host(
    [variant~='link'][slot='invoker'][aria-expanded='true']:not(:disabled)
  ) {
    color: var(--_link-color);
    background-color: color-mix(
      in srgb,
      var(--c-color-mix-active),
      transparent
    );
    box-shadow: none;
  }

  /* Skipping the palette block isn't enough on a surface that sets only its
     text color; plain has no fill of its own, so it can follow that text. */
  :host([variant~='plain'][inherit]) {
    color: inherit;
  }

  @media (hover: hover) {
    :host([variant~='plain'][inherit]:not(:disabled):not(.loading):hover) {
      color: inherit;
    }
  }

  :host([variant~='plain'][inherit]:not(:disabled):not(.loading):active),
  :host([variant~='plain'][inherit].is-active:not(:disabled):not(.loading)),
  :host([variant~='plain'][inherit][slot='invoker'][aria-expanded='true']) {
    color: inherit;
  }

  /* A plain button has no fill of its own, so it's tinted with its own color
     instead: hovered, pressed (marked active) and, as a popover's invoker,
     open. A selected one, such as in a button group, keeps the loud fill. */
  :host([variant~='plain']:not([inherit])),
  :host([variant~='plain'][inherit]) {
    --c-color-fill-quiet: transparent;
    --c-color-mix-hover: currentColor 5%;
    --c-color-mix-active: currentColor 12%;
  }

  :host([variant~='plain']:not([aria-pressed='true'])) {
    --c-color-fill-loud: color-mix(in srgb, currentColor 12%, transparent);
    --c-color-on-loud: var(--c-color-on-quiet);
    --c-color-border-loud: transparent;
  }

  :host([variant~='plain'][inherit]:not([aria-pressed='true'])) {
    --c-color-on-loud: currentColor;
  }

  :host(
    [variant~='plain'][slot='invoker'][aria-expanded='true']:not(:disabled)
  ) {
    background-color: color-mix(in srgb, currentColor 12%, transparent);
  }

  :host([variant~='plain']:not(:disabled):not(.loading):active) {
    box-shadow: none;
  }

  /* After the variants, which switch the sizer off: xsmall draws under
     the minimum target size, so the hit area has to come from the sizer. */
  :host([size~='xsmall'])::before {
    content: '';
    display: block;
    position: absolute;
    /* Physical on purpose: paired with the translate below to center the
       sizer, which the logical properties would push off-center in RTL. */
    /* stylelint-disable liberty/use-logical-spec */
    top: 50%;
    left: 50%;
    /* stylelint-enable liberty/use-logical-spec */
    transform: translate(-50%, -50%);
    min-height: var(--c-size-touch-target-sm);
    min-width: var(--c-size-touch-target-sm);
    width: 100%;
    height: 100%;
  }

  /* None — completely unstyled; provides behavior only. */
  :host([variant~='none']) {
    appearance: none;
    background-color: transparent;
    border-color: transparent;
    border-width: 0;
    color: inherit;
    font: inherit;
    padding: 0;
    min-height: auto;
    min-width: auto;

    &::before {
      display: none;
    }

    .button-content {
      padding: 0;
    }
  }

  :host([variant~='none']:hover),
  :host([variant~='none']:active) {
    background-color: transparent;
    color: inherit;
  }

  /* A selected button keeps its selected look while hovered. After the
     variants' hover rules, which would otherwise paint over it. */
  :host([variant][active]:not(:disabled):not(.loading):hover),
  :host([variant].is-active:not(:disabled):not(.loading):hover) {
    background-color: var(--c-color-fill-loud);
    color: var(--c-color-on-loud);
    border-color: var(--c-color-border-loud);
  }

  /* Muted rather than recolored, so each variant keeps its own look. */
  :host([disabled]) {
    opacity: 0.5;
    user-select: none;
  }

  :host(:state(fieldset-disabled)) {
    opacity: 0.5;
    user-select: none;
  }

  .button-content {
    display: flex;
    align-items: center;
    width: 100%;
  }

  .prefix,
  .suffix {
    display: inline-flex;
    flex-direction: column;
    justify-content: center;
    align-items: center;
  }

  .button-content--spaced-prefix .prefix {
    margin-inline-end: var(--c-spacing-sm);
  }

  .button-content--spaced-suffix .suffix {
    margin-inline-start: var(--c-spacing-sm);
  }

  .shortcut {
    --c-shortcut-shadow: none;
    margin-inline-start: var(--c-spacing-md);
    margin-inline-end: calc(var(--c-spacing) / -2);
  }

  .button-content--start {
    justify-content: start;
  }

  .button-content--end {
    justify-content: end;
  }

  /*
  Link mode: the inner <a> is the full interactive surface.
  Move inline padding from :host to the anchor so the whole button is clickable.
   */
  :host([href]:not([disabled])) {
    padding-inline: 0;

    /* The host's minimum-target sizer is positioned, so it paints above
       the (non-positioned) anchor and swallows every pointer click before it
       can activate the link. Recreate the overlay on the anchor instead, so
       the full target navigates. */

    &::before {
      display: none;
    }
  }

  .link {
    position: relative;
    display: flex;
    align-items: center;
    justify-content: inherit;
    gap: inherit;
    inline-size: 100%;
    /* Stretch to the host's full cross size so the whole button (including
       block padding) is the clickable link. The host's height is indefinite
       (min-height), so a percentage min-block-size would not resolve. */
    align-self: stretch;
    color: inherit;
    font: inherit;
    text-decoration: none;
    padding-inline: var(
      --c-button-spacing-inline,
      var(--c-form-control-spacing-inline)
    );
    border-radius: inherit;
    outline: none;

    /* Same minimum click area as the host's :host::before (WCAG 2.5.5), but as
       part of the anchor so clicks on it follow the link. */

    &::before {
      content: '';
      position: absolute;
      /* Physical on purpose: translate(-50%, -50%) centers against the
         physical left edge in both directions. */
      /* stylelint-disable liberty/use-logical-spec */
      top: 50%;
      left: 50%;
      /* stylelint-enable liberty/use-logical-spec */
      transform: translate(-50%, -50%);
      min-height: var(--_link-min-height, 44px);
      min-width: var(--_link-min-width, 44px);
      width: 100%;
      height: 100%;
    }
  }

  /* The anchor takes focus instead of the host, so it draws the host's ring.
     The browser's own ring would also wrap the click-area overlay above. */
  .link:focus-visible {
    outline: var(--c-focus-outline-width) solid var(--c-color-focus-outline);
    outline-offset: calc(var(--c-focus-outline-offset) + var(--_border-width));
  }

  :host([href][size~='xsmall']:not([disabled])) .link {
    --_link-min-height: var(--c-size-touch-target-sm);
    --_link-min-width: var(--c-size-touch-target-sm);
    padding-inline: var(--c-button-spacing-inline, var(--c-spacing-xs));
  }

  :host([href][size~='small']:not([disabled])) .link {
    padding-inline: var(--c-button-spacing-inline, var(--c-spacing-sm));
  }

  :host([href][size~='large']:not([disabled])) .link {
    padding-inline: var(--c-button-spacing-inline, var(--c-spacing-lg));
  }

  /* Only an icon-only link sits flush in its square; one with a label keeps
     its padding. */
  :host([href][size~='zero']:not([disabled])) .link,
  :host([href][icon]:empty:not([disabled])) .link {
    padding-inline: 0;
  }

  .label--text {
    display: block;
    ${ji}
  }

  :host([flush]) .label--text {
    text-box: normal;
    padding-block: 0;
  }

  :host(
    :is(
      [variant~='fill'],
      [variant~='solid'],
      [variant~='primary'],
      [variant~='danger'],
      [variant~='plain'],
      [variant~='danger-plain']
    )
  ) {
    --_divider-left: var(--c-button-divider-start-color, transparent);
    --_divider-right: var(--c-button-divider-end-color, transparent);
    background-image:
      linear-gradient(to right, var(--_divider-left) 1px, transparent 1px),
      linear-gradient(to left, var(--_divider-right) 1px, transparent 1px);
    background-origin: border-box;
  }

  :host(:dir(rtl)) {
    --_divider-left: var(--c-button-divider-end-color, transparent);
    --_divider-right: var(--c-button-divider-start-color, transparent);
  }

  /* Ellipsis (action menu) icons read small at a small button's icon size */
  craft-icon[name='ellipsis'],
  ::slotted(craft-icon[name='ellipsis']) {
    --c-icon-size: var(--c-size-icon-sm, calc(12rem / 16));
  }
`,Pi=Object.prototype.toString;function Fi(e){return typeof e==`function`||Pi.call(e)===`[object Function]`}function Ii(e){var t=Number(e);return isNaN(t)?0:t===0||!isFinite(t)?t:(t>0?1:-1)*Math.floor(Math.abs(t))}var Li=2**53-1;function Ri(e){var t=Ii(e);return Math.min(Math.max(t,0),Li)}function zi(e,t){var n=Array,r=Object(e);if(e==null)throw TypeError(`Array.from requires an array-like object - not null or undefined`);if(t!==void 0&&!Fi(t))throw TypeError(`Array.from: when provided, the second argument must be a function`);for(var i=Ri(r.length),a=Fi(n)?Object(new n(i)):Array(i),o=0,s;o<i;)s=r[o],t?a[o]=t(s,o):a[o]=s,o+=1;return a.length=i,a}function Bi(e){"@babel/helpers - typeof";return Bi=typeof Symbol==`function`&&typeof Symbol.iterator==`symbol`?function(e){return typeof e}:function(e){return e&&typeof Symbol==`function`&&e.constructor===Symbol&&e!==Symbol.prototype?`symbol`:typeof e},Bi(e)}function Vi(e,t){if(!(e instanceof t))throw TypeError(`Cannot call a class as a function`)}function Hi(e,t){for(var n=0;n<t.length;n++){var r=t[n];r.enumerable=r.enumerable||!1,r.configurable=!0,`value`in r&&(r.writable=!0),Object.defineProperty(e,Gi(r.key),r)}}function Ui(e,t,n){return t&&Hi(e.prototype,t),n&&Hi(e,n),Object.defineProperty(e,"prototype",{writable:!1}),e}function Wi(e,t,n){return t=Gi(t),t in e?Object.defineProperty(e,t,{value:n,enumerable:!0,configurable:!0,writable:!0}):e[t]=n,e}function Gi(e){var t=Ki(e,`string`);return Bi(t)==`symbol`?t:t+``}function Ki(e,t){if(Bi(e)!=`object`||!e)return e;var n=e[Symbol.toPrimitive];if(n!==void 0){var r=n.call(e,t||`default`);if(Bi(r)!=`object`)return r;throw TypeError(`@@toPrimitive must return a primitive value.`)}return(t===`string`?String:Number)(e)}var qi=typeof Set>`u`?Set:function(){function e(){var t=arguments.length>0&&arguments[0]!==void 0?arguments[0]:[];Vi(this,e),Wi(this,`items`,void 0),this.items=t}return Ui(e,[{key:`add`,value:function(e){return this.has(e)===!1&&this.items.push(e),this}},{key:`clear`,value:function(){this.items=[]}},{key:`delete`,value:function(e){var t=this.items.length;return this.items=this.items.filter(function(t){return t!==e}),t!==this.items.length}},{key:`forEach`,value:function(e){var t=this;this.items.forEach(function(n){e(n,n,t)})}},{key:`has`,value:function(e){return this.items.indexOf(e)!==-1}},{key:`size`,get:function(){return this.items.length}}])}();function G(e){return e.localName??e.tagName.toLowerCase()}var Ji={article:`article`,aside:`complementary`,button:`button`,datalist:`listbox`,dd:`definition`,details:`group`,dialog:`dialog`,dt:`term`,fieldset:`group`,figure:`figure`,form:`form`,footer:`contentinfo`,h1:`heading`,h2:`heading`,h3:`heading`,h4:`heading`,h5:`heading`,h6:`heading`,header:`banner`,hr:`separator`,html:`document`,legend:`legend`,li:`listitem`,math:`math`,main:`main`,menu:`list`,nav:`navigation`,ol:`list`,optgroup:`group`,option:`option`,output:`status`,progress:`progressbar`,section:`region`,summary:`button`,table:`table`,tbody:`rowgroup`,textarea:`textbox`,tfoot:`rowgroup`,td:`cell`,th:`columnheader`,thead:`rowgroup`,tr:`row`,ul:`list`},Yi={caption:new Set([`aria-label`,`aria-labelledby`]),code:new Set([`aria-label`,`aria-labelledby`]),deletion:new Set([`aria-label`,`aria-labelledby`]),emphasis:new Set([`aria-label`,`aria-labelledby`]),generic:new Set([`aria-label`,`aria-labelledby`,`aria-roledescription`]),insertion:new Set([`aria-label`,`aria-labelledby`]),none:new Set([`aria-label`,`aria-labelledby`]),paragraph:new Set([`aria-label`,`aria-labelledby`]),presentation:new Set([`aria-label`,`aria-labelledby`]),strong:new Set([`aria-label`,`aria-labelledby`]),subscript:new Set([`aria-label`,`aria-labelledby`]),superscript:new Set([`aria-label`,`aria-labelledby`])};function Xi(e,t){return[`aria-atomic`,`aria-busy`,`aria-controls`,`aria-current`,`aria-description`,`aria-describedby`,`aria-details`,`aria-dropeffect`,`aria-flowto`,`aria-grabbed`,`aria-hidden`,`aria-keyshortcuts`,`aria-label`,`aria-labelledby`,`aria-live`,`aria-owns`,`aria-relevant`,`aria-roledescription`].some(function(n){var r;return e.hasAttribute(n)&&!((r=Yi[t])!=null&&r.has(n))})}function Zi(e,t){return Xi(e,t)}function Qi(e){var t=ea(e);if(t===null||ta.indexOf(t)!==-1){var n=$i(e);if(ta.indexOf(t||``)===-1||Zi(e,n||``))return n}return t}function $i(e){var t=Ji[G(e)];if(t!==void 0)return t;switch(G(e)){case`a`:case`area`:case`link`:if(e.hasAttribute(`href`))return`link`;break;case`img`:return e.getAttribute(`alt`)===``&&!Zi(e,`img`)?`presentation`:`img`;case`input`:var n=e.type;switch(n){case`button`:case`image`:case`reset`:case`submit`:return`button`;case`checkbox`:case`radio`:return n;case`range`:return`slider`;case`email`:case`tel`:case`text`:case`url`:return e.hasAttribute(`list`)?`combobox`:`textbox`;case`search`:return e.hasAttribute(`list`)?`combobox`:`searchbox`;case`number`:return`spinbutton`;default:return null}case`select`:return e.hasAttribute(`multiple`)||e.size>1?`listbox`:`combobox`}return null}function ea(e){var t=e.getAttribute(`role`);if(t!==null){var n=t.trim().split(` `)[0];if(n.length>0)return n}return null}var ta=[`presentation`,`none`];function K(e){return e!==null&&e.nodeType===e.ELEMENT_NODE}function na(e){return K(e)&&G(e)===`caption`}function ra(e){return K(e)&&G(e)===`input`}function ia(e){return K(e)&&G(e)===`optgroup`}function aa(e){return K(e)&&G(e)===`select`}function oa(e){return K(e)&&G(e)===`table`}function sa(e){return K(e)&&G(e)===`textarea`}function ca(e){var t=(e.ownerDocument===null?e:e.ownerDocument).defaultView;if(t===null)throw TypeError(`no window available`);return t}function la(e){return K(e)&&G(e)===`fieldset`}function ua(e){return K(e)&&G(e)===`legend`}function da(e){return K(e)&&G(e)===`slot`}function fa(e){return K(e)&&e.ownerSVGElement!==void 0}function pa(e){return K(e)&&G(e)===`svg`}function ma(e){return fa(e)&&G(e)===`title`}function ha(e,t){if(K(e)&&e.hasAttribute(t)){var n=e.getAttribute(t).split(` `),r=e.getRootNode?e.getRootNode():e.ownerDocument;return n.map(function(e){return r.getElementById(e)}).filter(function(e){return e!==null})}return[]}function ga(e,t){return K(e)?t.indexOf(Qi(e))!==-1:!1}function _a(e){return e.trim().replace(/\s\s+/g,` `)}function va(e,t){if(!K(e))return!1;if(e.hasAttribute(`hidden`)||e.getAttribute(`aria-hidden`)===`true`)return!0;var n=t(e);return n.getPropertyValue(`display`)===`none`||n.getPropertyValue(`visibility`)===`hidden`}function ya(e){return ga(e,[`button`,`combobox`,`listbox`,`textbox`])||ba(e,`range`)}function ba(e,t){if(!K(e))return!1;switch(t){case`range`:return ga(e,[`meter`,`progressbar`,`scrollbar`,`slider`,`spinbutton`]);default:throw TypeError(`No knowledge about abstract role '${t}'. This is likely a bug :(`)}}function xa(e,t){var n=zi(e.querySelectorAll(t));return ha(e,`aria-owns`).forEach(function(e){n.push.apply(n,zi(e.querySelectorAll(t)))}),n}function Sa(e){return aa(e)?e.selectedOptions||xa(e,`[selected]`):xa(e,`[aria-selected="true"]`)}function Ca(e){return ga(e,ta)}function wa(e){return na(e)}function Ta(e){return ga(e,[`button`,`cell`,`checkbox`,`columnheader`,`gridcell`,`heading`,`label`,`legend`,`link`,`menuitem`,`menuitemcheckbox`,`menuitemradio`,`option`,`radio`,`row`,`rowheader`,`switch`,`tab`,`tooltip`,`treeitem`])}function Ea(e){return!1}function Da(e){return ra(e)||sa(e)?e.value:e.textContent||``}function Oa(e){var t=e.getPropertyValue(`content`);return/^["'].*["']$/.test(t)?t.slice(1,-1):``}function ka(e){var t=G(e);return t===`button`||t===`input`&&e.getAttribute(`type`)!==`hidden`||t===`meter`||t===`output`||t===`progress`||t===`select`||t===`textarea`}function Aa(e){if(ka(e))return e;var t=null;return e.childNodes.forEach(function(e){if(t===null&&K(e)){var n=Aa(e);n!==null&&(t=n)}}),t}function ja(e){if(e.control!==void 0)return e.control;var t=e.getAttribute(`for`);return t===null?Aa(e):e.ownerDocument.getElementById(t)}function Ma(e){var t=e.labels;if(t===null)return t;if(t!==void 0)return zi(t);if(!ka(e))return null;var n=e.ownerDocument;return zi(n.querySelectorAll(`label`)).filter(function(t){return ja(t)===e})}function Na(e){var t=e.assignedNodes();return t.length===0?zi(e.childNodes):t}function Pa(e){var t=arguments.length>1&&arguments[1]!==void 0?arguments[1]:{},n=new qi,r=typeof Map>`u`?void 0:new Map,i=ca(e),a=t.compute,o=a===void 0?`name`:a,s=t.computedStyleSupportsPseudoElements,c=s===void 0?t.getComputedStyle!==void 0:s,l=t.getComputedStyle,u=l===void 0?i.getComputedStyle.bind(i):l,d=t.hidden,f=d!==void 0&&d,p=function(e,t){if(t!==void 0)throw Error(`use uncachedGetComputedStyle directly for pseudo elements`);if(r===void 0)return u(e);var n=r.get(e);if(n)return n;var i=u(e,t);return r.set(e,i),i};function m(e,t){var n=``;if(K(e)&&c&&(n=`${Oa(u(e,`::before`))} ${n}`),(da(e)?Na(e):zi(e.childNodes).concat(ha(e,`aria-owns`))).forEach(function(e){var r=v(e,{isEmbeddedInLabel:t.isEmbeddedInLabel,isReferenced:!1,recursion:!0}),i=(K(e)?p(e).getPropertyValue(`display`):`inline`)===`inline`?``:` `;n+=`${i}${r}${i}`}),K(e)&&c){var r=Oa(u(e,`::after`));n=`${n} ${r}`}return n.trim()}function h(e,t){var r=e.getAttributeNode(t);return r!==null&&!n.has(r)&&r.value.trim()!==``?(n.add(r),r.value):null}function g(e){return K(e)?h(e,`title`):null}function _(e){if(!K(e))return null;if(la(e)){n.add(e);for(var t=zi(e.childNodes),r=0;r<t.length;r+=1){var i=t[r];if(ua(i))return v(i,{isEmbeddedInLabel:!1,isReferenced:!1,recursion:!1})}}else if(oa(e)){n.add(e);for(var a=zi(e.childNodes),o=0;o<a.length;o+=1){var s=a[o];if(na(s))return v(s,{isEmbeddedInLabel:!1,isReferenced:!1,recursion:!1})}}else if(pa(e)){n.add(e);for(var c=zi(e.childNodes),l=0;l<c.length;l+=1){var u=c[l];if(ma(u))return u.textContent}return null}else if(G(e)===`img`||G(e)===`area`){var d=h(e,`alt`);if(d!==null)return d}else if(ia(e)){var f=h(e,`label`);if(f!==null)return f}if(ra(e)&&(e.type===`button`||e.type===`submit`||e.type===`reset`)){var p=h(e,`value`);if(p!==null)return p;if(e.type===`submit`)return`Submit`;if(e.type===`reset`)return`Reset`}var g=Ma(e);if(g!==null&&g.length!==0)return n.add(e),zi(g).map(function(e){return v(e,{isEmbeddedInLabel:!0,isReferenced:!1,recursion:!0})}).filter(function(e){return e.length>0}).join(` `);if(ra(e)&&e.type===`image`){var _=h(e,`alt`);if(_!==null)return _;var y=h(e,`title`);return y===null?`Submit Query`:y}if(ga(e,[`button`])){var b=m(e,{isEmbeddedInLabel:!1,isReferenced:!1});if(b!==``)return b}return null}function v(e,t){if(n.has(e))return``;if(!f&&va(e,p)&&!t.isReferenced)return n.add(e),``;var r=K(e)?e.getAttributeNode(`aria-labelledby`):null,i=r!==null&&!n.has(r)?ha(e,`aria-labelledby`):[];if(o===`name`&&!t.isReferenced&&i.length>0)return n.add(r),i.map(function(e){return v(e,{isEmbeddedInLabel:t.isEmbeddedInLabel,isReferenced:!0,recursion:!1})}).join(` `);var a=t.recursion&&ya(e)&&o===`name`;if(!a){var s=(K(e)&&e.getAttribute(`aria-label`)||``).trim();if(s!==``&&o===`name`)return n.add(e),s;if(!Ca(e)){var c=_(e);if(c!==null)return n.add(e),c}}if(ga(e,[`menu`]))return n.add(e),``;if(a||t.isEmbeddedInLabel||t.isReferenced){if(ga(e,[`combobox`,`listbox`])){n.add(e);var l=Sa(e);return l.length===0?ra(e)?e.value:``:zi(l).map(function(e){return v(e,{isEmbeddedInLabel:t.isEmbeddedInLabel,isReferenced:!1,recursion:!0})}).join(` `)}if(ba(e,`range`))return n.add(e),e.hasAttribute(`aria-valuetext`)?e.getAttribute(`aria-valuetext`):e.hasAttribute(`aria-valuenow`)?e.getAttribute(`aria-valuenow`):e.getAttribute(`value`)||``;if(ga(e,[`textbox`]))return n.add(e),Da(e)}if(Ta(e)||K(e)&&t.isReferenced||wa(e)||Ea(e)){var u=m(e,{isEmbeddedInLabel:t.isEmbeddedInLabel,isReferenced:!1});if(u!==``)return n.add(e),u}if(e.nodeType===e.TEXT_NODE)return n.add(e),e.textContent||``;if(t.recursion)return n.add(e),m(e,{isEmbeddedInLabel:t.isEmbeddedInLabel,isReferenced:!1});var d=g(e);return d===null?(n.add(e),``):(n.add(e),d)}return _a(v(e,{isEmbeddedInLabel:!1,isReferenced:o===`description`,recursion:!1}))}function Fa(e){return ga(e,[`caption`,`code`,`deletion`,`emphasis`,`generic`,`insertion`,`none`,`paragraph`,`presentation`,`strong`,`subscript`,`superscript`])}function Ia(e){var t=arguments.length>1&&arguments[1]!==void 0?arguments[1]:{};return Fa(e)?``:Pa(e,t)}var La=e=>{var t=new WeakMap,r=new WeakSet,i=new WeakMap;class a extends e{constructor(...e){super(...e),_(this,r),this.action=null,this.feedback=null,this.feedbackDuration=1e3,this.actionState=O.Idle,this.feedbackMessage=null,x(this,t,null),x(this,i,e=>{this.disabled?e.preventDefault():Ee(this.action)&&(e.preventDefault(),this.triggerAction(e))})}connectedCallback(){super.connectedCallback(),this.addEventListener(`click`,v(i,this))}disconnectedCallback(){this.removeEventListener(`click`,v(i,this)),b(r,this,o).call(this),super.disconnectedCallback()}setActionState(e,t={}){this.actionState=e,this.feedbackMessage=t.message??null,this.dispatchEvent(new CustomEvent(`craft-state-change`,{bubbles:!0,composed:!0,detail:{state:e,actionType:Ee(this.action)?.type,...t}}))}async triggerAction(e){let n=Ee(this.action);if(n){b(r,this,o).call(this);try{let t=await Oe(n,{trigger:this,sourceEvent:e,onRequest:()=>this.setActionState(O.Loading,this.feedback?.loading)});this.setActionState(O.Success,{...this.feedback?.success,...t?{data:t}:{}})}catch(e){this.setActionState(O.Error,{message:e instanceof Error?e.message:void 0,...this.feedback?.error??{}})}finally{b(r,this,o).call(this),this.isConnected?y(t,this,setTimeout(()=>{y(t,this,null),this.setActionState(O.Idle)},this.feedbackDuration)):(this.actionState=O.Idle,this.feedbackMessage=null)}}}}function o(){v(t,this)!==null&&(clearTimeout(v(t,this)),y(t,this,null))}return n([c({type:Object})],a.prototype,`action`,void 0),n([c({type:Object})],a.prototype,`feedback`,void 0),n([c({type:Number,attribute:`feedback-duration`})],a.prototype,`feedbackDuration`,void 0),n([c({reflect:!0,attribute:`action-state`})],a.prototype,`actionState`,void 0),n([d()],a.prototype,`feedbackMessage`,void 0),a},Ra,za={Primary:`primary`,Danger:`danger`,DangerPlain:`danger-plain`,Solid:`solid`,Fill:`fill`,Outline:`outline`,Dashed:`dashed`,Plain:`plain`,Link:`link`,None:`none`},Ba=e=>e.key===` `||e.key===`Enter`,Va=new WeakMap;function Ha(e){let t=document.createElement(`button`);return t.type=`submit`,t.tabIndex=-1,t.setAttribute(`aria-hidden`,`true`),t.style.cssText=`position:absolute;inset-block-start:0;inset-inline-start:0;width:1px;height:1px;padding:0;border:0;overflow:hidden;clip-path:inset(50%);white-space:nowrap;`,t.addEventListener(`click`,t=>{t.stopPropagation(),t.preventDefault(),e()}),t}function Ua(e){for(let t=e.parentElement?.closest(`fieldset`);t;t=t.parentElement?.closest(`fieldset`))if(t.disabled&&!t.querySelector(`:scope > legend`)?.contains(e))return!0;return!1}var Wa=new WeakMap;function Ga(e,t){let n=Wa.get(e);if(!n){let t=new Set,r=new MutationObserver(e=>{e.some(e=>e.target instanceof HTMLFieldSetElement)&&t.forEach(e=>e())});r.observe(e,{attributes:!0,attributeFilter:[`disabled`],subtree:!0}),n={observer:r,watchers:t},Wa.set(e,n)}n.watchers.add(t)}function Ka(e,t){let n=Wa.get(e);n&&(n.watchers.delete(t),n.watchers.size||(n.observer.disconnect(),Wa.delete(e)))}var qa=new WeakMap,Ja=new WeakMap,q=new WeakSet,Ya=new WeakMap,Xa=new WeakMap,Za=new WeakMap,Qa=new WeakMap,$a=new WeakMap,eo=new WeakMap,to=new WeakMap,no=new WeakMap,ro=new WeakMap,io=new WeakMap,ao=new WeakMap,oo=new WeakMap,so=new WeakMap,co=new WeakMap,J=class t extends ee(La(u)){get form(){let e=this.getAttribute(`form`);if(e===null)return this.closest(`form`);let t=this.getRootNode().getElementById?.(e);return t instanceof HTMLFormElement?t:null}static get observedAttributes(){return[...super.observedAttributes,`form`]}attributeChangedCallback(e,t,n){super.attributeChangedCallback(e,t,n),e===`form`&&b(q,this,mo).call(this)}constructor(){super(),_(this,q),this.type=`button`,this.disabled=!1,this.fieldsetDisabled=!1,x(this,qa,this.attachInternals?.()),x(this,Ja,!1),x(this,Ya,()=>{this.fieldsetDisabled=Ua(this)}),x(this,Xa,!1),x(this,Za,void 0),x(this,Qa,e=>{lo.call(b(q,this))?(e.preventDefault(),e.stopImmediatePropagation()):this.type!==`button`&&(y(Za,this,e),v(Xa,this)||setTimeout(()=>b(q,this,po).call(this,e)))}),x(this,$a,()=>{let e=this.active;this.active=!0;let t=()=>{this.active=e,document.removeEventListener(`mouseup`,t,!0),document.removeEventListener(`dragend`,t,!0)};document.addEventListener(`mouseup`,t,!0),document.addEventListener(`dragend`,t,!0)}),x(this,eo,e=>{if(e.composedPath()[0]!==this||(e.key===` `&&e.preventDefault(),this.active||!Ba(e)))return;this.active=!0;let t=e=>{Ba(e)&&(this.active=!1,document.removeEventListener(`keyup`,t,!0))};document.addEventListener(`keyup`,t,!0)}),x(this,to,e=>{Ba(e)&&e.composedPath()[0]===this&&this.click()}),x(this,no,null),x(this,ro,null),x(this,io,e=>{!this.toggle||lo.call(b(q,this))||this.loading||this.dispatchEvent(new CustomEvent(`craft-toggle`,{bubbles:!0,composed:!0,cancelable:!0,detail:{active:!this.active,sourceEvent:e}}))}),this.variant=za.Fill,this.inherit=!1,this.size=`medium`,this.active=!1,this.toggle=!1,this.loading=!1,this.focusableWhenDisabled=!1,this.align=`center`,this.icon=null,this.href=null,this.target=null,this.rel=null,this.download=null,this.iconPosition=`prefix`,this._accessibleName=``,this._hasAccessibilityError=!1,this._hostLabel=null,this._content={label:!1,textLabel:!1,prefix:!1,suffix:!1},x(this,ao,null),x(this,oo,null),x(this,so,!1),x(this,co,null),this.linkHostStateApplied=!1,this.originalType=null,this.addEventListener(`click`,v(Qa,this),{capture:!0}),this.addEventListener(`mousedown`,v($a,this)),this.addEventListener(`keydown`,v(eo,this)),this.addEventListener(`keyup`,v(to,this))}click(){if(!(lo.call(b(q,this))||v(Xa,this))){y(Xa,this,!0);try{super.click()}finally{y(Xa,this,!1)}v(Za,this)&&b(q,this,po).call(this,v(Za,this))}}connectedCallback(){super.connectedCallback(),this._hostLabel=this.getAttribute(`aria-label`),this.hasAttribute(`role`)||this.setAttribute(`role`,`button`),this.syncLinkHostState(),v(Ya,this).call(this),y(no,this,this.getRootNode()),Ga(v(no,this),v(Ya,this)),b(q,this,mo).call(this),this.addEventListener(`click`,v(io,this)),b(q,this,go).call(this),y(oo,this,new MutationObserver(()=>{b(q,this,go).call(this),this._hostLabel=this.getAttribute(`aria-label`),this.hasUpdated&&b(q,this,_o).call(this)})),v(oo,this).observe(this,{childList:!0,characterData:!0,subtree:!0,attributes:!0,attributeFilter:[`slot`,`aria-label`,`aria-labelledby`,`title`]}),this.hasUpdated&&!this._accessibleName.trim()&&b(q,this,_o).call(this)}disconnectedCallback(){super.disconnectedCallback(),this.removeEventListener(`click`,v(io,this)),v(oo,this)?.disconnect(),y(oo,this,null),b(q,this,xo).call(this),b(q,this,ho).call(this),v(no,this)&&(Ka(v(no,this),v(Ya,this)),y(no,this,null))}willUpdate(e){super.willUpdate(e),e.has(`actionState`)&&e.get(`actionState`)!==void 0&&(this.loading=this.actionState===O.Loading)}updated(e){super.updated(e),(e.has(`href`)||e.has(`disabled`))&&this.syncLinkHostState();let n=e.has(`disabled`)||e.has(`fieldsetDisabled`)||e.has(`href`);if(e.has(`type`))b(q,this,mo).call(this);else if(n&&v(ro,this)){let e=Va.get(v(ro,this));e&&uo.call(t,v(ro,this),e)}if(n&&(lo.call(b(q,this))?this.getAttribute(`aria-disabled`)!==`true`&&(this.setAttribute(`aria-disabled`,`true`),y(Ja,this,!0)):v(Ja,this)&&(this.removeAttribute(`aria-disabled`),y(Ja,this,!1)),this.fieldsetDisabled&&!this.href?v(qa,this)?.states?.add(`fieldset-disabled`):v(qa,this)?.states?.delete(`fieldset-disabled`)),(n||e.has(`focusableWhenDisabled`))&&(this.disabled?this.tabIndex=this.focusableWhenDisabled?0:-1:lo.call(b(q,this))?this.tabIndex=-1:this.isLink||(this.tabIndex=0)),e.has(`shortcut`)){let e=this.getAttribute(`aria-keyshortcuts`),t=this.shortcutAriaKeys;(e===null||e===v(ao,this))&&(t?this.setAttribute(`aria-keyshortcuts`,t):this.removeAttribute(`aria-keyshortcuts`),y(ao,this,t))}this.toggle&&(e.has(`active`)||e.has(`toggle`))&&this.setAttribute(`aria-pressed`,String(this.active)),e.has(`loading`)&&(this.loading?this.announceLoading():e.get(`loading`)&&this.clearLoadingAnnouncement())}announceLoading(){this.liveRegion.textContent=e(`Loading`)}clearLoadingAnnouncement(){this.liveRegion.textContent=``}syncLinkHostState(){this.isLink?(this.linkHostStateApplied||(this.originalType=this.type),this.setAttribute(`role`,`presentation`),this.removeAttribute(`tabindex`),this.type=`button`,this.linkHostStateApplied=!0):this.linkHostStateApplied&&=(this.setAttribute(`role`,`button`),this.type=this.originalType??`button`,this.disabled||(this.tabIndex=0),!1)}firstUpdated(e){super.firstUpdated(e),b(q,this,_o).call(this)}get isLink(){return!!this.href&&!this.disabled}get computedTarget(){return g(this.href,this.target)}render(){let e=this._content.prefix||!!this.icon&&this.iconPosition===`prefix`,t=this._content.suffix||!!this.icon&&this.iconPosition===`suffix`,n=i`
      <div
        class="${I({"button-content":!0,"button-content--spaced-prefix":e&&this._content.label,"button-content--spaced-suffix":t&&this._content.label,"button-content--icon-only":!!this.icon&&!this._content.label&&!this._content.prefix&&!this._content.suffix,"button-content--start":this.align===`start`,"button-content--end":this.align===`end`,"a11y-error":this._hasAccessibilityError})}"
        part="content"
      >
        <slot name="prefix" class="prefix" part="prefix">
          ${this.icon&&this.iconPosition===`prefix`?i`<craft-icon name="${this.icon}"></craft-icon>`:s}
        </slot>
        <slot
          class="${I({label:!0,"label--text":this._content.textLabel})}"
          part="label"
        ></slot>
        <slot name="suffix" class="suffix" part="suffix">
          ${this.icon&&this.iconPosition===`suffix`?i`<craft-icon name="${this.icon}"></craft-icon>`:s}
        </slot>
        ${this.shortcutKeys?i`<craft-shortcut
                class="shortcut"
                aria-hidden="true"
                ?alt="${this.shortcutKeys.alt}"
                ?shift="${this.shortcutKeys.shift}"
                >${this.shortcutKeys.key}</craft-shortcut
              >`:s}
      </div>
      ${this.loading?i`<craft-spinner part="spinner" inert></craft-spinner>`:s}
      <span class="cp-visually-hidden" role="status" data-live-region></span>
    `;if(this.isLink){let e=this.computedTarget,t=this._hostLabel?.trim()||null,r=!this.target&&!!e;return i`
        <a
          class="link"
          part="link"
          href="${this.href}"
          target="${e??s}"
          rel="${h(e,this.rel)??s}"
          download="${this.download??s}"
          aria-label="${t??s}"
          aria-describedby="${t&&r?`new-tab-cue`:s}"
          >${n}${r?i`<span id="new-tab-cue" class="cp-visually-hidden"
                  >${m()}</span
                >`:s}</a
        >
      `}return n}};Ra=J;function lo(){return this.disabled||!this.href&&Ua(this)}function uo(e,t){let n=fo.call(Ra,t.owners);if(t.button.disabled=n?lo.call(b(q,n)):!1,!n)return;let r=[...e.elements].find(e=>e!==t.button&&(e instanceof HTMLButtonElement||e instanceof HTMLInputElement)&&e.type===`submit`);if(r&&!(n.compareDocumentPosition(r)&Node.DOCUMENT_POSITION_FOLLOWING)){t.button.remove();return}let i=r;for(let e=r?.parentElement?.closest(`fieldset`);e&&!e.contains(n);e=e.parentElement?.closest(`fieldset`))i=e;i?t.button.nextElementSibling!==i&&i.before(t.button):e.lastElementChild!==t.button&&e.append(t.button),e.contains(t.button)?t.button.removeAttribute(`form`):t.button.setAttribute(`form`,e.id)}function fo(e){let[t]=[...e].sort((e,t)=>e.compareDocumentPosition(t)&Node.DOCUMENT_POSITION_FOLLOWING?-1:1);return t}function po(e){if(v(Za,this)!==e||(y(Za,this,void 0),e.defaultPrevented||lo.call(b(q,this))))return;let t=this.form;this.type===`submit`?t?.requestSubmit():this.type===`reset`&&t?.reset()}function mo(){let e=this.isConnected&&this.type===`submit`?this.form:null;if(e===v(ro,this)||(b(q,this,ho).call(this),!e))return;let t=Va.get(e);if(!t){let n=new Set;t={button:Ha(()=>fo.call(Ra,n)?.click()),owners:n},Va.set(e,t)}t.owners.add(this),y(ro,this,e),uo.call(Ra,e,t)}function ho(){let e=v(ro,this);if(!e)return;let t=Va.get(e);y(ro,this,null),t&&(t.owners.delete(this),uo.call(Ra,e,t),queueMicrotask(()=>{!t.owners.size&&Va.get(e)===t&&(t.button.remove(),Va.delete(e))}))}function go(){let e=e=>Array.from(this.childNodes).some(t=>t instanceof Element?(t.getAttribute(`slot`)||null)===e:e===null&&t.nodeType===Node.TEXT_NODE&&!!t.textContent?.trim()),t=e(null)&&!Array.from(this.children).some(e=>!e.slot&&!e.classList.contains(`sr-only`)),n={label:e(null),textLabel:t,prefix:e(`prefix`),suffix:e(`suffix`)};(n.label!==this._content.label||n.textLabel!==this._content.textLabel||n.prefix!==this._content.prefix||n.suffix!==this._content.suffix)&&(this._content=n)}function _o(){v(so,this)||(y(so,this,!0),ne(()=>{y(so,this,!1),b(q,this,vo).call(this)},{timeout:1e3}))}function vo(){if(!this.isConnected)return;let e=this.isLink?this.shadowRoot?.querySelector(`a.link`)??this:this;this._accessibleName=Ia(e);let t=this._accessibleName.trim()===``;t&&!b(q,this,yo).call(this)?b(q,this,bo).call(this):this._hasAccessibilityError=t}function yo(){return typeof this.checkVisibility==`function`?this.checkVisibility({visibilityProperty:!0}):this.getClientRects().length>0}function bo(){v(co,this)||typeof ResizeObserver>`u`||(y(co,this,new ResizeObserver(()=>{b(q,this,yo).call(this)&&(b(q,this,xo).call(this),b(q,this,vo).call(this))})),v(co,this).observe(this))}function xo(){v(co,this)?.disconnect(),y(co,this,null)}J.styles=[Mi,N,k,Ni],n([c({reflect:!0})],J.prototype,`type`,void 0),n([c({type:Boolean,reflect:!0})],J.prototype,`disabled`,void 0),n([d()],J.prototype,`fieldsetDisabled`,void 0),n([c({reflect:!0})],J.prototype,`variant`,void 0),n([c({reflect:!0,type:Boolean})],J.prototype,`inherit`,void 0),n([c({reflect:!0})],J.prototype,`size`,void 0),n([c({reflect:!0})],J.prototype,`value`,void 0),n([c({reflect:!0,type:Boolean})],J.prototype,`active`,void 0),n([c({type:Boolean,reflect:!0})],J.prototype,`toggle`,void 0),n([c({reflect:!0,type:Boolean})],J.prototype,`loading`,void 0),n([c({attribute:`focusable-when-disabled`,type:Boolean,reflect:!0})],J.prototype,`focusableWhenDisabled`,void 0),n([c({reflect:!0})],J.prototype,`flush`,void 0),n([c()],J.prototype,`align`,void 0),n([c()],J.prototype,`icon`,void 0),n([c({reflect:!0})],J.prototype,`href`,void 0),n([c()],J.prototype,`target`,void 0),n([c()],J.prototype,`rel`,void 0),n([c()],J.prototype,`download`,void 0),n([c({attribute:`icon-position`})],J.prototype,`iconPosition`,void 0),n([p(`[data-live-region]`)],J.prototype,`liveRegion`,void 0),n([d()],J.prototype,`_accessibleName`,void 0),n([d()],J.prototype,`_hasAccessibilityError`,void 0),n([d()],J.prototype,`_hostLabel`,void 0),n([d()],J.prototype,`_content`,void 0),customElements.get(`craft-button`)||customElements.define(`craft-button`,J);var So=new WeakMap,Co=new WeakMap,wo=new WeakSet,To=new WeakMap,Eo=new WeakMap,Do=class extends W{static get styles(){return[...super.styles,a`
        .input-group__container {
          position: relative;
        }

        .input-group__prefix {
          position: absolute;
          inset-block: 0;
          inset-inline-start: 0;
          z-index: 1;
          border: none;
          background: none;
          pointer-events: none;
        }

        .input-group__prefix + .input-group__input ::slotted([slot='input']) {
          --_input-start-start-radius: var(
            --c-input-radius,
            var(--c-radius-sm)
          );
          --_input-end-start-radius: var(--c-input-radius, var(--c-radius-sm));
          padding-inline-start: calc(var(--c-input-spacing-inline) * 2 + 1em);
        }

        .input-group__prefix
          + .input-group__input:not(:has(+ .input-group__suffix))
          ::slotted([slot='input']) {
          --c-focus-outline-style: inherit;
          --c-focus-outline-offset: inherit;
        }

        .input-group__input {
          position: relative;
        }

        .input-search__clear {
          position: absolute;
          z-index: 1;
          inset-block: 0;
          inset-inline-end: var(--_clear-inset);
          display: flex;
          align-items: center;
        }

        :host {
          --_clear-inset: calc(
            (var(--_control-height) - var(--c-size-control-sm)) / 2
          );
        }

        :host([clearable]) .input-group__input ::slotted([slot='input']) {
          padding-inline-end: calc(
            var(--c-size-control-sm) + var(--_clear-inset) * 2
          );
        }

        .input-group__suffix {
          grid-auto-flow: column;
          padding-inline: 0;
        }

        ::slotted([slot='suffix']:not(craft-button)) {
          padding-inline: var(--c-input-spacing-inline);
        }

        :host(:not([inline-suffix])) ::slotted(craft-button[slot='suffix']) {
          margin-inline: 0;
        }
      `]}constructor(){super(),_(this,wo),x(this,So,null),x(this,Co,!1),x(this,To,e=>{e.key===`Escape`&&e.target===this._control&&b(wo,this,Oo).call(this)&&(e.preventDefault(),e.stopPropagation(),y(Co,this,!0),this.clear())}),x(this,Eo,e=>{e.key===`Escape`&&v(Co,this)&&(e.stopPropagation(),y(Co,this,!1))}),this.inputMode=`search`,this.addEventListener(`keydown`,v(To,this),{capture:!0}),this.addEventListener(`keyup`,v(Eo,this),{capture:!0})}connectedCallback(){!this.label&&!this.querySelector(`:scope > [slot="label"]`)&&(this.label=e(`Search`)),this.hasAttribute(`label-sr-only`)||(this.labelSrOnly=!0),this.placeholder||=e(`Search`),super.connectedCallback(),this._control?.setAttribute(`enterkeyhint`,`search`),this._control?.hasAttribute(`autocomplete`)||this._control?.setAttribute(`autocomplete`,`off`),b(wo,this,ko).call(this)}updated(e){super.updated(e),(e.has(`value`)||e.has(`disabled`)||e.has(`readOnly`))&&b(wo,this,ko).call(this)}_inputGroupInputTemplate(){return i`
      <div class="input-group__input">
        <slot name="input"></slot>
        <div class="input-search__clear">
          <slot name="search-clear"></slot>
        </div>
      </div>
    `}get slots(){return{...super.slots,prefix:()=>i`<craft-icon slot="prefix" name="search"></craft-icon>`}}clear(){this.disabled||this.readOnly||(this.value=``,this._control?.dispatchEvent(new Event(`input`,{bubbles:!0,composed:!0})),this._control?.focus(),this.dispatchEvent(new CustomEvent(`clear`,{bubbles:!0,composed:!0})))}};function Oo(){return this.value!==``}function ko(){let e=b(wo,this,Oo).call(this)&&!this.disabled&&!this.readOnly;e&&!v(So,this)?(y(So,this,b(wo,this,Ao).call(this)),this.append(v(So,this)),this.toggleAttribute(`clearable`,!0),this.requestUpdate()):!e&&v(So,this)&&(v(So,this).contains(document.activeElement)&&this._control?.focus(),v(So,this).remove(),y(So,this,null),this.toggleAttribute(`clearable`,!1),this.requestUpdate())}function Ao(){let t=document.createElement(`craft-button`);t.slot=`search-clear`,t.setAttribute(`data-search-clear`,``),t.setAttribute(`type`,`button`),t.setAttribute(`icon`,``),t.setAttribute(`size`,`small`),t.setAttribute(`variant`,`plain`),t.addEventListener(`click`,()=>this.clear());let n=document.createElement(`craft-icon`);return n.setAttribute(`name`,`xmark`),n.setAttribute(`label`,e(`Clear search`)),t.append(n),t.updateComplete.then(()=>{t.tabIndex=-1}),t}customElements.get(`craft-input-search`)||customElements.define(`craft-input-search`,Do);function jo(e){Object.assign(e.style,{marginBlock:`calc(var(--c-spacing-sm) - var(--c-spacing-xs))`,marginInline:`0`,border:`0`,borderBlockStart:`1px solid var(--c-color-neutral-border-quiet)`})}var Mo=class t extends U{constructor(...t){super(...t),this.label=e(`Actions`),this.icon=`ellipsis`,this.disabled=!1,this.searchable=!1,this.uid=qe(),this._generatedInvoker=null,this._generatedContent=null,this._searchContainer=null,this._searchInput=null,this._searchField=null,this._onItemClick=e=>{let t=e.currentTarget;this.open=!1,this.actions===void 0&&this._dispatchChange(t)},this._onSearchKeydown=e=>{if(e.key===`ArrowDown`||e.key===`ArrowUp`){let t=this._getNavigableItems();t.length&&(e.preventDefault(),(e.key===`ArrowDown`?t[0]:t[t.length-1])?.focus())}else e.key===`Enter`&&e.preventDefault()},this._onOverlayShow=()=>{if(!this.open)return;if(this.searchable){this._searchInput?.focus();return}let e=this._getNavigableItems()[0];e?.hasUpdated===!1?e.updateComplete.then(()=>{this.open&&e.focus()}):e?.focus()},this._onContentKeydown=e=>{if(this._searchContainer?.contains(e.target))return;let t=this._getNavigableItems(),n=e.target?.closest?.(`craft-action-item`)??null,r=n?t.indexOf(n):-1;if(e.key===`ArrowDown`||e.key===`ArrowUp`){if(!t.length)return;e.preventDefault();let n;n=e.key===`ArrowDown`?r===-1?0:(r+1)%t.length:r===-1?t.length-1:(r-1+t.length)%t.length,t[n]?.focus()}else if(e.key===`Home`||e.key===`End`){if(!t.length)return;e.preventDefault(),(e.key===`Home`?t[0]:t[t.length-1])?.focus()}else e.key===` `&&!this.searchable&&n?.href?(e.preventDefault(),(n.shadowRoot?.querySelector(`a[href]`)??n).click()):n&&this._redirectTypingToSearch(e)},this._onContentSlotChange=()=>{this._syncSearchInput(),this._addEventListeners()},this._onInvokerSlotChange=()=>{if(this.actions===void 0)return;let e=!!this._generatedInvoker;this._renderDataDrivenMenu(),e!==!!this._generatedInvoker&&(this._syncInvoker(),this._setupInvoker())}}_addEventListeners(){let e=this.contentNodes[0];e&&(this._bindContent(e),this._observeContent(e))}_observeContent(e){this._contentObserver?.disconnect(),this._contentObserver=new MutationObserver(()=>this._bindContent(e)),this._contentObserver.observe(e,{childList:!0,subtree:!0})}_bindContent(e){e.querySelectorAll(`craft-action-item`).forEach(e=>e.addEventListener(`click`,this._onItemClick)),e.querySelectorAll(`hr`).forEach(jo)}_dispatchChange(e){this.dispatchEvent(new CustomEvent(`craft-select`,{bubbles:!0,composed:!0,detail:{item:e}}))}_setupInvoker(){let e=this.invokerNodes[0];e&&(e.id||=`invoker-${this.uid}`,e.setAttribute(`aria-controls`,`content-${this.uid}`)),this._syncInvokerDisabled()}_syncInvokerDisabled(){let e=this.invokerNodes[0];if(!e)return;this.disabled?e.setAttribute(`aria-disabled`,`true`):e.removeAttribute(`aria-disabled`);let t=e;t.updateComplete&&!t.hasUpdated&&t.updateComplete.then(()=>this._syncInvokerDisabled())}_setupContent(){let e=this.contentNodes[0];e&&(e.setAttribute(`id`,`content-${this.uid}`),e.setAttribute(`role`,`none`)),this._wireContentKeydown()}_setupOverlay(){super._setupOverlay(),this._setupInvoker(),this._setupContent(),this._addEventListeners()}_teardownOverlay(){this._contentObserver?.disconnect(),this._contentObserver=void 0,super._teardownOverlay()}_overlayShown(){super._overlayShown(),this.updateComplete.then(this._onOverlayShow)}firstUpdated(e){super.firstUpdated(e),this.shadowRoot?.querySelector(`slot[name="invoker"]`)?.addEventListener(`slotchange`,this._onInvokerSlotChange),this.shadowRoot?.querySelector(`slot[name="content"]`)?.addEventListener(`slotchange`,this._onContentSlotChange),this._syncSearchInput()}willUpdate(e){if(super.willUpdate(e),e.has(`open`)&&this.open&&this.disabled){this.open=!1;return}if(e.has(`open`)&&this.open&&this.querySelectorAll(`craft-action-item`).forEach(e=>{e.closest(`craft-action-menu`)===this&&e.renderNow?.()}),this.actions===void 0){this._removeGeneratedNodes();return}let t=e.has(`open`)&&this.open&&this._hasActionsProvider();(e.has(`actions`)||e.has(`label`)||e.has(`icon`)||e.has(`disabled`)||t||!this._generatedContent)&&this._renderDataDrivenMenu()}updated(e){super.updated(e),e.has(`disabled`)&&this._syncInvokerDisabled(),e.has(`open`)&&!this.open&&e.get(`open`)&&this._resetSearchFilter(),e.has(`searchable`)&&this._syncSearchInput(),this.actions!==void 0&&(e.has(`open`)&&this.open&&this._hasActionsProvider()&&(this._setupContent(),this._addEventListeners()),(e.has(`actions`)||e.has(`label`)||e.has(`icon`))&&this._rewireGeneratedMenu())}_rewireGeneratedMenu(){this._syncInvoker(),this._setupInvoker(),this._setupContent(),this._addEventListeners()}_hasSlottedInvoker(){return Array.from(this.children).some(e=>e.slot===`invoker`&&e!==this._generatedInvoker)}_removeGeneratedNodes(){this._generatedInvoker?.isConnected&&this._generatedInvoker.remove(),this._generatedContent?.isConnected&&this._generatedContent.remove(),this._generatedInvoker=null,this._generatedContent=null}_normalizeActions(e){return e.map(e=>e.type===`hr`||e.type===`display`?e:e.type===`group`?{...e,items:this._normalizeActions(e.items)}:`href`in e&&e.href?{...e,type:`link`,label:e.label??``}:{...e,type:e.type??`button`,label:e.label??``})}_sortActions(e){return e.map(e=>e.type===`group`?{...e,items:this._sortActions(e.items)}:e).sort((e,t)=>+(`variant`in e&&e.variant===Pe.Danger)-(`variant`in t&&t.variant===Pe.Danger))}_applyItemProps(e,t){let n=new Set([`type`,`label`,`onClick`,`href`,`keywords`,`attributes`]);for(let[r,i]of Object.entries(t))if(!(n.has(r)||i===void 0))try{e[r]=i}catch{}}_renderItem(e){if(e.type===`group`){let t=document.createDocumentFragment();if(e.heading){let n=document.createElement(`div`);n.className=`action-menu__heading`,n.textContent=e.heading,n.setAttribute(`role`,`presentation`),Object.assign(n.style,{paddingBlock:`var(--c-spacing-xs)`,paddingInline:`calc(var(--c-spacing-sm) * 2 + 1px) var(--c-spacing-md)`,fontSize:`var(--c-text-sm)`,fontWeight:`bold`}),t.appendChild(n)}for(let n of e.items){let e=this._renderItem(n);e&&t.appendChild(e)}return t}if(e.type===`hr`){let e=document.createElement(`hr`);return e.className=`action-menu__separator`,jo(e),e}if(e.type===`display`)return typeof e.node==`function`?e.node():e.node;let t=document.createElement(`craft-action-item`);if(e.type===`link`&&(t.href=e.href),this._applyItemProps(t,e),e.keywords&&t.setAttribute(`data-keywords`,e.keywords),e.label&&(t.textContent=e.label),typeof e.onClick==`function`){let n=e.onClick;t.addEventListener(`click`,e=>n(e))}return t.addEventListener(`click`,()=>this._dispatchChange(e)),t}_resolveActions(){return typeof this.actions==`function`?this.actions():this.actions??[]}_hasActionsProvider(){return typeof this.actions==`function`}_renderDataDrivenMenu(){let e=this._sortActions(this._normalizeActions(this._resolveActions()));if(this._hasSlottedInvoker())this._generatedInvoker?.isConnected&&this._generatedInvoker.remove(),this._generatedInvoker=null;else{if(!this._generatedInvoker){let e=document.createElement(`craft-button`);e.setAttribute(`slot`,`invoker`),e.setAttribute(`type`,`button`),e.setAttribute(`icon`,``),e.setAttribute(`size`,`small`),e.setAttribute(`inherit`,`true`),e.setAttribute(`variant`,`plain`),this._generatedInvoker=e,this.appendChild(e)}this._generatedInvoker.disabled=this.disabled,this._generatedInvoker.toggleAttribute(`disabled`,this.disabled),r(i`<craft-icon
          name="${this.icon}"
          label="${this.label}"
        ></craft-icon>`,this._generatedInvoker)}if(!this._generatedContent){let e=document.createElement(`div`);e.setAttribute(`slot`,`content`),this._generatedContent=e,this.appendChild(e)}let t=this._generatedContent;t.replaceChildren();for(let n of e){let e=this._renderItem(n);e&&t.appendChild(e)}let n=!1;for(let e of t.children)e.classList.contains(`action-menu__heading`)?e.style.marginBlockStart=n?`var(--c-spacing-md)`:``:e.tagName===`CRAFT-ACTION-ITEM`&&(n=!0);this._syncSearchInput()}_getContentNode(){return this._generatedContent?this._generatedContent:Array.from(this.children).find(e=>e.slot===`content`)??null}_syncSearchInput(){let e=this._getContentNode();this._wireContentKeydown(),!this.searchable||!e?(this._searchContainer?.isConnected&&this._searchContainer.remove(),e&&this._clearFilterAttributes(e)):(this._searchContainer||=this._buildSearchContainer(),e.firstElementChild!==this._searchContainer&&e.prepend(this._searchContainer))}_buildSearchContainer(){let t=document.createElement(`div`);t.className=`action-menu__search`;let n=document.createElement(`style`);n.textContent=`
      craft-action-menu [data-search-hidden] {
        display: none !important;
      }
      craft-action-menu .action-menu__search {
        padding: var(--c-spacing-sm);
      }
      craft-action-menu .action-menu__search input::placeholder {
        color: var(--c-form-control-placeholder);
        opacity: 1;
      }
    `,t.appendChild(n);let r=document.createElement(`input`);r.setAttribute(`aria-label`,e(`Search`)),r.addEventListener(`input`,()=>{this._applySearchFilter(r.value)}),r.addEventListener(`keydown`,this._onSearchKeydown);let i=document.createElement(`craft-input-search`);return i.setAttribute(`size`,`small`),r.slot=`input`,i.append(r),t.appendChild(i),this._searchInput=r,this._searchField=i,t}_getFilterableItems(e){return Array.from(e.querySelectorAll(t._filterableItemsSelector)).filter(n=>{if(this._searchContainer?.contains(n))return!1;let r=n.parentElement?.closest(t._filterableItemsSelector);return!r||!e.contains(r)})}_itemMatchesSearch(e,t){return`${e.textContent??``} ${e.getAttribute(`data-keywords`)??``}`.toLowerCase().includes(t)}_applySearchFilter(e){let t=this._getContentNode();if(!t)return;let n=e.trim().toLowerCase();for(let e of this._getFilterableItems(t))!n||this._itemMatchesSearch(e,n)?e.removeAttribute(`data-search-hidden`):e.setAttribute(`data-search-hidden`,``)}_clearFilterAttributes(e){e.querySelectorAll(`[data-search-hidden]`).forEach(e=>e.removeAttribute(`data-search-hidden`))}_resetSearchFilter(){this._searchField&&(this._searchField.value=``);let e=this._getContentNode();e&&this._clearFilterAttributes(e)}_getNavigableItems(){let e=this._getContentNode();return e?Array.from(e.querySelectorAll(`craft-action-item`)).filter(e=>!e.hasAttribute(`hidden`)&&!e.hasAttribute(`data-search-hidden`)):[]}_wireContentKeydown(){this._getContentNode()?.addEventListener(`keydown`,this._onContentKeydown)}_redirectTypingToSearch(e){if(!this.searchable||!this._searchInput||(e.key.length!==1||e.ctrlKey||e.metaKey||e.altKey)&&e.key!==`Backspace`)return;e.preventDefault();let t=this._searchInput;t.focus(),t.value=e.key===`Backspace`?t.value.slice(0,-1):t.value+e.key,this._applySearchFilter(t.value)}};Mo.styles=[...U.styles,a`
      ::slotted([slot='content']) {
        display: grid;
        /* Keep items within the popover, however wide their content. */
        grid-template-columns: minmax(0, 1fr);
        gap: var(--c-spacing-xs);
        padding: var(--c-spacing-sm);
        font-size: var(--c-text-base);
        font-weight: 400;
      }

      :host([disabled]) ::slotted([slot='invoker']) {
        cursor: not-allowed;
        opacity: 0.5;
        pointer-events: none;
      }
    `],Mo._filterableItemsSelector=`craft-action-item, li, button`,n([c({attribute:!1})],Mo.prototype,`actions`,void 0),n([c()],Mo.prototype,`label`,void 0),n([c()],Mo.prototype,`icon`,void 0),n([c({type:Boolean,reflect:!0})],Mo.prototype,`disabled`,void 0),n([c({type:Boolean,reflect:!0})],Mo.prototype,`searchable`,void 0),n([D({slot:`invoker`})],Mo.prototype,`invokerNodes`,void 0),n([D({slot:`content`})],Mo.prototype,`contentNodes`,void 0),customElements.get(`craft-action-menu`)||customElements.define(`craft-action-menu`,Mo);var No=a`
  /* Square, so it sits close to neighboring icon buttons */
  craft-button {
    cursor: move;
    padding-inline: 0;
  }

  /* The move icon reads small at a small button's icon size */
  craft-icon {
    --c-icon-size: var(--c-size-icon-sm, calc(12rem / 16));
  }

  /* Between the reorder actions and the moves. */
  .separator {
    margin: 0;
    border: 0;
    border-block-start: 1px solid var(--c-color-neutral-border-quiet);
  }

  :host([disabled]) {
    cursor: default;
    opacity: 0.25;
    pointer-events: none;
  }
`,Y=class extends u{constructor(){super(),this.label=null,this.position=`middle`,this.orientation=`vertical`,this.moves=[],this.variant=`plain`,this.disabled=!1,this.nested=!1,this.canIndent=!1,this.canOutdent=!1,this._hasFocus=!1,this._movedWhileFocused=!1,this._stopMenuEvent=e=>{e.target===e.currentTarget&&e.stopPropagation()},this.addEventListener(`focusin`,()=>{this._hasFocus=!0}),this.addEventListener(`focusout`,e=>{let t=e.relatedTarget;t instanceof Node&&!this.contains(t)?this._hasFocus=!1:t||setTimeout(()=>{this.isConnected&&!this.matches(`:focus-within`)&&(this._hasFocus=!1)})})}connectedCallback(){if(super.connectedCallback(),!this._movedWhileFocused)return;this._movedWhileFocused=!1;let e=document.activeElement;e&&e!==document.body||this._focusInvoker()}disconnectedCallback(){super.disconnectedCallback(),this._hasFocus&&(this._movedWhileFocused=!0,setTimeout(()=>{this._movedWhileFocused=!1,this.isConnected||(this._hasFocus=!1)}))}updated(e){super.updated(e),e.has(`disabled`)&&(this.disabled?this.setAttribute(`aria-disabled`,`true`):this.removeAttribute(`aria-disabled`))}_focusInvoker(){this.shadowRoot?.querySelector(`craft-button`)?.focus()}_canMove(e){switch(e){case`up`:return this.position!==`first`&&this.position!==`only`;case`down`:return this.position!==`last`&&this.position!==`only`;case`indent`:return this.nested&&this.canIndent;case`outdent`:return this.nested&&this.canOutdent}}_reorder(e){!this.disabled&&this._canMove(e)&&(this.matches(`:focus-within`)&&this._focusInvoker(),this.dispatchEvent(new CustomEvent(`craft-reorder`,{detail:{direction:e},bubbles:!0,composed:!0})))}_move(e){this.disabled||this.dispatchEvent(new CustomEvent(`craft-move`,{detail:{value:e},bubbles:!0,composed:!0}))}_isRtl(){return(this.closest(`[dir]`)?.getAttribute(`dir`)??document.documentElement.getAttribute(`dir`))?.toLowerCase()===`rtl`}render(){let t=this.label??e(`Reorder`),n=this.orientation===`horizontal`,r=n&&this._isRtl(),a=n?r?`arrow-right`:`arrow-left`:`arrow-up`,o=n?r?`arrow-left`:`arrow-right`:`arrow-down`,c=e(n?`Move forward`:`Move up`),l=e(n?`Move backward`:`Move down`);return i`
      <craft-action-menu
        ?disabled="${this.disabled}"
        @craft-show=${this._stopMenuEvent}
        @craft-hide=${this._stopMenuEvent}
        @craft-after-show=${this._stopMenuEvent}
        @craft-after-hide=${this._stopMenuEvent}
        @craft-select=${this._stopMenuEvent}
      >
        <craft-button
          slot="invoker"
          type="button"
          icon
          inherit
          size="small"
          variant="${this.variant}"
          flush=${Ie(this.flush)}
          ?disabled="${this.disabled}"
        >
          <craft-icon label="${t}">
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 448 512">
              <path
                fill="currentColor"
                d="M71.3 295.6c-21.9-21.9-21.9-57.3 0-79.2s57.3-21.9 79.2 0 21.9 57.3 0 79.2-57.4 21.9-79.2 0Zm113.1-113.1c-21.9-21.9-21.9-57.3 0-79.2s57.3-21.9 79.2 0c21.9 21.9 21.9 57.3 0 79.2s-57.3 21.8-79.2 0Zm0 147c21.9-21.9 57.3-21.9 79.2 0 21.9 21.9 21.9 57.3 0 79.2s-57.3 21.9-79.2 0c-21.9-21.8-21.9-57.3 0-79.2Zm113.1-113.1c21.9-21.9 57.3-21.9 79.2 0s21.9 57.3 0 79.2-57.3 21.9-79.2 0c-21.8-21.9-21.8-57.3 0-79.2Z"
              />
            </svg>
          </craft-icon>
        </craft-button>

        <div slot="content">
          <craft-action-item
            icon="${a}"
            ?disabled="${!this._canMove(`up`)}"
            @click="${()=>this._reorder(`up`)}"
            data-action="moveUp"
            command="--move-up"
            >${c}</craft-action-item
          >
          <craft-action-item
            icon="${o}"
            ?disabled="${!this._canMove(`down`)}"
            @click="${()=>this._reorder(`down`)}"
            data-action="moveDown"
            command="--move-down"
            >${l}</craft-action-item
          >
          ${this.nested?i`
                  <craft-action-item
                    icon="${this._isRtl()?`arrow-left`:`arrow-right`}"
                    ?disabled="${!this._canMove(`indent`)}"
                    @click="${()=>this._reorder(`indent`)}"
                    data-action="indent"
                    >${e(`Indent`)}</craft-action-item
                  >
                  <craft-action-item
                    icon="${this._isRtl()?`arrow-right`:`arrow-left`}"
                    ?disabled="${!this._canMove(`outdent`)}"
                    @click="${()=>this._reorder(`outdent`)}"
                    data-action="outdent"
                    >${e(`Outdent`)}</craft-action-item
                  >
                `:s}
          ${this.moves.length>0?i`
                  <hr class="separator" />
                  ${this.moves.map(e=>i`
                      <craft-action-item
                        icon="${Ie(e.icon??void 0)}"
                        @click="${()=>this._move(e.value)}"
                        >${e.label}</craft-action-item
                      >
                    `)}
                `:s}
        </div>
      </craft-action-menu>
    `}};Y.styles=[No],n([c()],Y.prototype,`label`,void 0),n([c({reflect:!0})],Y.prototype,`position`,void 0),n([c({reflect:!0})],Y.prototype,`orientation`,void 0),n([c({attribute:!1})],Y.prototype,`moves`,void 0),n([c({reflect:!0})],Y.prototype,`variant`,void 0),n([c({reflect:!0})],Y.prototype,`flush`,void 0),n([c({reflect:!0,type:Boolean})],Y.prototype,`disabled`,void 0),n([c({reflect:!0,type:Boolean})],Y.prototype,`nested`,void 0),n([c({attribute:`can-indent`,type:Boolean})],Y.prototype,`canIndent`,void 0),n([c({attribute:`can-outdent`,type:Boolean})],Y.prototype,`canOutdent`,void 0),customElements.get(`craft-reorder-button`)||customElements.define(`craft-reorder-button`,Y);function Po(e){let[t]=e.composedPath();return t instanceof Element&&t.matches(`:focus-visible`)}function Fo(e){let t=document.activeElement;for(;t?.shadowRoot?.activeElement;)t=t.shadowRoot.activeElement;if(!t?.matches(`:focus-visible`))return!1;for(let n=t;n;){if(n===e)return!0;n=n.parentNode??(n instanceof ShadowRoot?n.host:null)}return!1}function Io(e){let t=e;return(t.disabled===!0||e.getAttribute(`aria-disabled`)===`true`)&&!t.focusableWhenDisabled}function Lo({invoker:e,content:t,show:n,hide:r,delayIn:i=0,delayOut:a=300}){let o=Fo(e),s=!1,c=!1,l,u=t=>{let{type:u}=t;t.pointerType!==`touch`&&(clearTimeout(l),u===`pointerdown`?(c=!0,s=!1,r()):(u===`pointerleave`&&t.currentTarget===e&&(c=!1),c||(o=u===`focusout`?!1:o||u===`focusin`&&Po(t),s=u===`pointerleave`?!1:s||u===`pointerenter`,l=(o||s)&&!Io(e)?setTimeout(n,i):setTimeout(r,a))))},d=[`pointerenter`,`pointerleave`],f=[`pointerenter`,`pointerleave`,`pointerdown`,`focusin`,`focusout`];for(let e of d)t.addEventListener(e,u);for(let t of f)e.addEventListener(t,u);return{reset(){o=!1,s=!1},setContent(e){for(let n of d)t.removeEventListener(n,u),e.addEventListener(n,u);t=e},teardown(){clearTimeout(l);for(let e of d)t.removeEventListener(e,u);for(let t of f)e.removeEventListener(t,u)}}}var X=new WeakMap,Ro=new WeakMap,zo=new WeakMap,Bo=new WeakMap,Z=new WeakMap,Vo=new WeakMap,Q=new WeakSet,Ho=new WeakMap,Uo=new WeakMap,Wo=new WeakMap,Go=new WeakMap,Ko=new WeakMap,qo=new WeakMap,Jo=class extends u{constructor(){super(),_(this,Q),this.open=!1,this.placement=`top`,this.trigger=`hover focus`,this.invokerRelation=`description`,x(this,X,null),x(this,Ro,qe(`tooltip`)),x(this,zo,null),x(this,Bo,null),x(this,Z,null),x(this,Vo,!1),x(this,Ho,()=>{v(Vo,this)&&this.invoker!==v(zo,this)?.node&&b(Q,this,ts).call(this)}),x(this,Uo,()=>{let e=Array.from(this.children).find(e=>e instanceof HTMLElement&&e.slot===`content`);if(!e||!this.isConnected||e===v(X,this))return;let t=v(zo,this);t&&b(Q,this,is).call(this,t.node,t.attribute),v(X,this)?.removeEventListener(`keydown`,v(Go,this),!0),v(X,this)?.removeEventListener(`keyup`,v(Ko,this),!0),y(X,this,null),y(Ro,this,qe(`tooltip`)),b(Q,this,es).call(this),t?(b(Q,this,rs).call(this,t.node,t.attribute),v(Bo,this)?.setContent(v(X,this)),this.reposition()):v(Vo,this)&&b(Q,this,ts).call(this)}),x(this,Wo,()=>{let e=!this.open;b(Q,this,as).call(this,e);let t=v(zo,this)?.node;e&&this.open&&t&&!$e(t)&&t.focus({preventScroll:!0})}),x(this,Go,e=>{e.key===`Escape`&&this.open&&e.preventDefault()}),x(this,Ko,e=>{e.key===`Escape`&&this.open&&!rt(e)&&(nt(e),b(Q,this,as).call(this,!1))}),x(this,qo,()=>{let e=v(X,this);if(!e||!v(Z,this))return;e.style.inlineSize=``;let t=ls(e).flatMap(e=>{let t=document.createRange();return t.selectNodeContents(e),Array.from(t.getClientRects())});if(new Set(t.map(e=>Math.round(e.top))).size<2)return;let n=Math.max(...t.map(e=>e.right))-Math.min(...t.map(e=>e.left)),r=getComputedStyle(e),i=r.boxSizing===`border-box`?parseFloat(r.paddingInlineStart)+parseFloat(r.paddingInlineEnd)+parseFloat(r.borderInlineStartWidth)+parseFloat(r.borderInlineEndWidth):0;e.style.inlineSize=`${Math.ceil(n+i)}px`,v(Z,this).forceUpdate()})}requestUpdate(e,t,n){super.requestUpdate(e,t,n),e===`open`&&ct(this)}get invoker(){if(this.for){let e=this.getRootNode();return typeof e.getElementById==`function`?e.getElementById(this.for)??void 0:void 0}return Array.from(this.children).find(e=>e instanceof HTMLElement&&e.slot===`invoker`)}async show(){b(Q,this,as).call(this,!0),await this.updateComplete}reposition(){v(Z,this)?.update()}async hide(){b(Q,this,as).call(this,!1),await this.updateComplete}render(){return i`
      <slot name="invoker" @slotchange=${v(Ho,this)}></slot>
      <div
        class="overlay-layer"
        role="none"
        popover=${ut?`manual`:s}
      >
        <div class="overlay-position">
          <slot name="content" @slotchange=${v(Uo,this)}></slot>
        </div>
      </div>
    `}connectedCallback(){v(X,this)&&v(X,this).parentNode!==this&&v(Uo,this).call(this),b(Q,this,es).call(this),super.connectedCallback(),this.hasUpdated&&!v(Vo,this)&&b(Q,this,$o).call(this)}disconnectedCallback(){super.disconnectedCallback(),b(Q,this,cs).call(this),this.updateComplete.then(()=>{this.isConnected?(this.invoker!==v(zo,this)?.node&&b(Q,this,ts).call(this),this.open&&b(Q,this,ss).call(this)):(b(Q,this,ns).call(this),this.open=!1,y(Vo,this,!1))})}firstUpdated(e){super.firstUpdated(e),b(Q,this,$o).call(this)}updated(e){super.updated(e),v(Vo,this)&&((e.has(`for`)||e.has(`trigger`)||e.has(`invokerRelation`))&&b(Q,this,ts).call(this),e.has(`open`)&&(this.open?b(Q,this,ss).call(this):b(Q,this,cs).call(this)),e.has(`placement`)&&v(Z,this)&&v(Z,this).setOptions(b(Q,this,os).call(this)))}};function Yo(){return v(X,this)}function Xo(){return this.shadowRoot?.querySelector(`.overlay-layer`)??null}function Zo(){return this.shadowRoot?.querySelector(`.overlay-position`)??null}function Qo(){return this.trigger.split(` `)}function $o(){y(Vo,this,!0),b(Q,this,ts).call(this),this.open&&b(Q,this,ss).call(this)}function es(){var e;if(v(X,this)?.isConnected)return;let t=Array.from(this.children).find(e=>e instanceof HTMLElement&&e.slot===`content`);t||(t=document.createElement(`div`),t.slot=`content`,t.append(...Array.from(this.childNodes).filter(e=>!(e instanceof Element)||e.slot===``)),this.append(t)),(e=t).id||(e.id=v(Ro,this)),y(Ro,this,t.id),t.setAttribute(`role`,`tooltip`),y(X,this,t),t.addEventListener(`keydown`,v(Go,this),!0),t.addEventListener(`keyup`,v(Ko,this),!0)}function ts(){b(Q,this,ns).call(this);let e=this.invoker,t=Yo.call(b(Q,this));if(!e||!t){b(Q,this,cs).call(this);return}let n=this.invokerRelation===`label`?`aria-labelledby`:`aria-describedby`;y(zo,this,{node:e,attribute:n}),b(Q,this,rs).call(this,e,n),e.addEventListener(`keydown`,v(Go,this),!0),e.addEventListener(`keyup`,v(Ko,this),!0),Qo.call(b(Q,this)).includes(`click`)?e.addEventListener(`click`,v(Wo,this)):Qo.call(b(Q,this)).includes(`manual`)||y(Bo,this,Lo({invoker:e,content:t,delayIn:200,delayOut:0,show:()=>b(Q,this,as).call(this,!0),hide:()=>b(Q,this,as).call(this,!1)})),this.open&&(v(Z,this)?.destroy(),y(Z,this,null),b(Q,this,ss).call(this))}function ns(){if(v(Bo,this)?.teardown(),y(Bo,this,null),!v(zo,this))return;let{node:e,attribute:t}=v(zo,this);e.removeEventListener(`keydown`,v(Go,this),!0),e.removeEventListener(`keyup`,v(Ko,this),!0),e.removeEventListener(`click`,v(Wo,this)),b(Q,this,is).call(this,e,t),y(zo,this,null)}function rs(e,t){let n=(e.getAttribute(t)??``).split(/\s+/);n.includes(v(Ro,this))||e.setAttribute(t,[...n,v(Ro,this)].filter(Boolean).join(` `))}function is(e,t){let n=(e.getAttribute(t)??``).split(/\s+/).filter(e=>e&&e!==v(Ro,this));n.length?e.setAttribute(t,n.join(` `)):e.removeAttribute(t)}function as(e){if(e===this.open)return;let t=new CustomEvent(e?`craft-before-show`:`craft-before-hide`,{cancelable:!0});this.dispatchEvent(t),t.defaultPrevented||(this.open=e)}function os(){return{strategy:`fixed`,placement:pt(this.placement,this),modifiers:mt(4)}}function ss(){let e=Xo.call(b(Q,this)),t=Zo.call(b(Q,this)),n=v(zo,this)?.node;this.isConnected&&e&&t&&n&&!v(Z,this)&&(dt(e),y(Z,this,cr(n,t,b(Q,this,os).call(this))),v(Z,this).forceUpdate(),requestAnimationFrame(v(qo,this)))}function cs(){let e=Xo.call(b(Q,this));v(Z,this)?.destroy(),y(Z,this,null),v(Bo,this)?.reset(),e&&ft(e)}Jo.styles=[ht,a`
      :host {
        display: contents;
      }

      :host([hidden]) {
        display: none;
      }

      ::slotted([slot='content']) {
        background-color: var(--c-color-black-fill-loud);
        border: 1px solid var(--c-color-black-border-loud);
        color: var(--c-color-black-on-loud);
        padding: var(--c-tooltip-padding, calc(4rem / 16) calc(8rem / 16));
        font-family: var(--c-font-body);
        font-size: var(--c-text-base);
        font-weight: 400;
        line-height: 1.3;
        border-radius: var(--c-radius-sm);
        box-shadow: var(--c-shadow-md);
        width: max-content;
        max-inline-size: var(--c-tooltip-max-width, min(45ch, 100vw - 2rem));
        overflow-wrap: break-word;
        /* wraps even where it's opened from text that doesn't, such as a table heading */
        white-space: normal;
        /* lines of even length, centered, so a wrapped tip doesn't leave one word on its own */
        text-align: center;
        text-wrap: balance;
      }
    `],n([c({type:Boolean,reflect:!0})],Jo.prototype,`open`,void 0),n([c({reflect:!0})],Jo.prototype,`for`,void 0),n([c({reflect:!0})],Jo.prototype,`placement`,void 0),n([c({reflect:!0})],Jo.prototype,`trigger`,void 0),n([c({attribute:`invoker-relation`})],Jo.prototype,`invokerRelation`,void 0);function ls(e){return Array.from(e.childNodes).flatMap(e=>e instanceof HTMLSlotElement?e.assignedNodes({flatten:!0}):[e])}customElements.get(`craft-tooltip`)||customElements.define(`craft-tooltip`,Jo);var us=new WeakMap,ds=new WeakMap,fs=new WeakMap,ps=new WeakSet,ms=class extends u{constructor(...t){super(...t),_(this,ps),this.label=e(`More Info`),this.icon=`circle-info`,this.disabled=!1,x(this,us,new AbortController),x(this,ds,null),x(this,fs,`info-icon-${Math.random().toString(36).slice(2,8)}`)}connectedCallback(){super.connectedCallback(),v(us,this).signal.aborted&&y(us,this,new AbortController);let{signal:e}=v(us,this);this.addEventListener(`craft-show`,()=>{gs._&&gs._!==this&&gs._.renderRoot.querySelector(`craft-tooltip`)?.hide(),gs._=this,b(ps,this,hs).call(this)},{signal:e}),this.addEventListener(`craft-after-hide`,()=>{gs._===this&&(gs._=null),v(ds,this)?.abort(),y(ds,this,null)},{signal:e})}disconnectedCallback(){gs._===this&&(gs._=null),v(ds,this)?.abort(),y(ds,this,null),v(us,this).abort(),super.disconnectedCallback()}render(){return i`
      <div class="cp-info-icon">
        <craft-button
          type="button"
          icon
          size="zero"
          variant="plain"
          id="${v(fs,this)}"
        >
          <craft-icon name="${this.icon}" label="${this.label}"></craft-icon>
        </craft-button>

        <craft-tooltip trigger="click" for="${v(fs,this)}"
          ><slot></slot
        ></craft-tooltip>
      </div>
    `}};function hs(){v(ds,this)?.abort(),y(ds,this,new AbortController),document.addEventListener(`pointerdown`,e=>{e.composedPath().includes(this)||this.renderRoot.querySelector(`craft-tooltip`)?.hide()},{capture:!0,signal:v(ds,this).signal})}ms.styles=a`
    /* a line tall, so it never makes the text it sits in taller; the button's
       target overflows it to stay large enough to tap */
    :host {
      position: relative;
      display: inline-flex;
      inline-size: 1lh;
      block-size: 1lh;
    }

    craft-button {
      position: absolute;
      inset-block-start: 50%;
      inset-inline-start: 50%;
      translate: -50% -50%;
      min-inline-size: var(--c-size-touch-target-sm);
      min-block-size: var(--c-size-touch-target-sm);
      cursor: help;
    }

    /* inset-inline-start measures from the right in RTL, so the x shift flips too */
    :host(:dir(rtl)) craft-button {
      translate: 50% -50%;
    }
  `;var gs={_:null};n([c()],ms.prototype,`label`,void 0),n([c()],ms.prototype,`icon`,void 0),n([c({type:Boolean,reflect:!0})],ms.prototype,`disabled`,void 0),n([p(`craft-tooltip`)],ms.prototype,`tooltip`,void 0),customElements.get(`craft-info-icon`)||customElements.define(`craft-info-icon`,ms);var _s=a`
  :host {
    position: relative;
    display: block;
  }

  /* A slotted control with a maxlength (reflected as has-maxlength) shrinks
     to its own width instead of spanning the column. width="full" spans
     despite a maxlength; width="auto" shrinks without one. Only the input
     shrinks: the heading (and its actions) and feedback still span the
     column, in line with other fields'. */
  :host([has-maxlength]:not([width='full'])) .input-group__container,
  :host([width='auto']) .input-group__container {
    width: fit-content;
    max-width: 100%;
  }

  /* Stop the input chrome from flexing back out to the available space, while
     still letting it shrink to the column: a long maxlength, such as a
     Title's 255 characters, sizes the input far wider than the column. */
  :host([has-maxlength]:not([width='full'])) .input-group__input,
  :host([width='auto']) .input-group__input {
    flex: 0 1 auto;
    min-width: 0;
  }

  :host([hidden]) {
    display: none;
  }

  /* The heading beside the control, with everything else under the control */
  :host([layout='inline']) .form-field {
    display: grid;
    grid-template-columns:
      var(--c-field-inline-label-size, fit-content(40%))
      minmax(0, 1fr);
    column-gap: var(--c-spacing-lg);
    align-items: start;
  }

  :host([layout='inline']) .form-field__group-one {
    line-height: var(--c-field-label-line-height, 1.2);
    /* the label's first line sits level with the middle of a standard control */
    padding-block-start: max(
      0px,
      calc((var(--c-input-height, var(--c-size-control-md)) - 1lh) / 2)
    );
  }

  :host([layout='inline']) .form-field__group-one > * {
    margin-block-end: 0;
  }

  :host([layout='inline']) .form-field__group-two {
    min-width: 0;
  }

  .form-field__status-indicator {
    position: absolute;
    inset-block-start: 0;
    inset-inline-start: calc(
      var(--c-field-indicator-inset, var(--c-spacing-lg)) * -1
    );
    width: 2px;
    height: 100%;
    cursor: help;
    z-index: 1;
    border-radius: 1px;
  }

  .form-field--modified .form-field__status-indicator {
    background-color: var(--c-field-modified-indicator, #7c3cf4);
    box-shadow: 0 0 5px
      color-mix(
        in srgb,
        var(--c-field-modified-indicator, #7c3cf4) 15%,
        transparent
      );
  }

  .form-field--outdated .form-field__status-indicator {
    background-color: var(--bg-pending, var(--c-status-pending-fill));
    box-shadow: 0 0 5px
      color-mix(
        in srgb,
        var(--bg-pending, var(--c-status-pending-fill)) 15%,
        transparent
      );
  }

  /* Heading row (the CP's .field > .heading) */
  .form-field__label {
    --_heading-gap: var(--c-spacing);
    --_label-text-bearing: calc(var(--c-spacing) * 0.375);
    position: relative;
    display: flex;
    flex-wrap: wrap;
    gap: var(--_heading-gap);
    align-items: center;
    font-size: var(--c-field-label-font-size, inherit);
    font-weight: var(--c-field-label-font-weight, 600);
    line-height: var(--c-field-label-line-height, 1.2);
    color: var(--c-field-label-color, inherit);
  }

  /* Pushes slotted label extras to the far end of the heading row. */
  .form-field__label .flex-grow {
    flex: 1 0 0;
  }

  .field-actions {
    display: flex;
    flex-wrap: nowrap;
    gap: var(--c-spacing-2xs, 0.125rem);
    align-items: center;

    /* Absolutely position so the label doesn't take up the height of the button */
    position: absolute;
    inset-inline-end: 0;
  }

  .field-actions--beside-label {
    position: static;
  }

  /* With end actions, the group fills the rest of the row, so they can sit
     at its end while the other actions stay beside the label. */
  .field-actions--fill {
    flex: 1 0 auto;
  }

  /* End actions, such as a “Hide” checkbox, are controls rather than part of
     the label, so their text doesn't take the heading's weight. */
  .field-actions__end {
    display: flex;
    flex-wrap: nowrap;
    gap: inherit;
    align-items: center;
    margin-inline-start: auto;
    font-weight: normal;
  }

  .field-actions--after-text {
    margin-inline-start: var(--_label-text-bearing);
  }

  ::slotted([slot='label']) {
    display: flex;
    flex-wrap: wrap;
    gap: var(--_heading-gap);
    align-items: center;
    line-height: var(--c-field-label-line-height, inherit);
  }

  .read-only-badge,
  ::slotted([slot='label-badge']) {
    font-size: calc(11rem / 16);
    font-weight: normal;
    line-height: 1.45;
    padding-block: 0;
    padding-inline: 0.25em;
    border: 1px solid var(--c-color-neutral-border-quiet);
    border-radius: var(--c-radius-sm, 3px);
  }

  .read-only-badge {
    background-color: var(--c-color-neutral-fill-quiet);
    color: var(--c-color-neutral-on-quiet);
  }

  /* Input container (.field > .input in the CP) */
  .input-group {
    position: relative;
  }

  .input-group.ltr {
    direction: ltr;
  }

  .input-group.rtl {
    direction: rtl;
  }

  .input-group.disabled {
    opacity: 0.5;
    cursor: not-allowed;
  }

  .input-group__container {
    display: flex;
  }

  .input-group__input {
    flex: 1;
    display: flex;
    /* Let the chrome shrink below its content's intrinsic width (e.g. a
       slotted input with a large size attribute), instead of blowing out
       of the column. */
    min-width: 0;
  }

  .input-group__container > .input-group__input ::slotted(.form-control) {
    flex: 1 1 auto;
    /* A flex item's automatic minimum size is its content, so a control wider
       than the column — a Matrix field's row of add buttons, say — would push
       out of the field instead of shrinking. The input-group__input wrapper
       needs the same escape hatch one level up. */
    min-width: 0;
    margin: 0;
    font-size: 100%;
  }

  /* Error styling hook, mirroring .field.has-errors / .input.errors */
  :host([has-errors='true']) {
    ::slotted([slot='label']) {
      color: var(--c-color-danger-on-quiet);
    }

    ::slotted([slot='input']) {
      border-color: var(--c-color-danger-border-loud);
    }

    .form-field__feedback {
      color: var(--c-color-danger-on-quiet);
    }
  }
`,$=class extends Ei(u){constructor(...t){super(...t),this.required=!1,this.translatable=!1,this.translationDescription=e(`This field is translatable.`),this.fieldset=!1,this.hasErrors=!1,this.layout=`block`,this.instructionsPosition=`before`,this.instructionsSrOnly=!1,this.__hasSlot=new xi(this,`heading-prefix`,`label-extra`,`actions`,`end-actions`,`heading-suffix`),this.__lightDomObserver=new MutationObserver(()=>this.__onLightDomChanged()),this.__controlWidthObserver=new MutationObserver(()=>this.__syncControlWidth()),this.__enhancedInput=null}connectedCallback(){super.connectedCallback(),this.__enhancedInput=this._control??null,this.__lightDomObserver.observe(this,{childList:!0}),this.__controlWidthObserver.observe(this,{attributeFilter:[`width`],subtree:!0}),this.__syncHasErrors(),this.__syncHasMaxlength(),this.__syncControlWidth(),this.updateComplete.then(()=>{this._labelNode&&this.addToAriaLabelledBy(this._labelNode),this.__wireDescribedBy()})}__syncHasMaxlength(){let e=this.querySelector(`:scope > [slot="input"]`);this.toggleAttribute(`has-maxlength`,!(!e?.hasAttribute(`maxlength`)||e.matches(`textarea, craft-textarea`)))}__syncControlWidth(){if(this.width!==void 0)return;let e=this.querySelector(`:scope > [slot="input"]`)?.getAttribute(`width`);(e===`full`||e===`auto`)&&(this.width=e)}disconnectedCallback(){super.disconnectedCallback(),this.__lightDomObserver.disconnect(),this.__controlWidthObserver.disconnect()}updated(e){super.updated(e),e.has(`helpText`)&&this.__wireDescribedBy(),e.has(`fieldset`)&&this.__syncFieldsetSemantics(),(e.has(`label`)||e.has(`required`)||e.has(`translatable`)||e.has(`translationDescription`))&&this.__syncLabelDecorations()}get control(){return this._control??void 0}get _resolvedOrientation(){return this.orientation?this.orientation:(this.closest(`[dir]`)?.getAttribute(`dir`)??document.documentElement.getAttribute(`dir`))?.toLowerCase()===`rtl`?`rtl`:`ltr`}_enhanceLightDomA11y(){super._enhanceLightDomA11y(),this.__wireDescribedBy(),this.__syncFieldsetSemantics()}addToAriaLabelledBy(e,t={}){let n=this.__formControlTarget();n?n.addToAriaLabelledBy(e,{...t,idPrefix:`field-${t.idPrefix??`label`}`}):this.fieldset||!this.__hasNativeLabelTarget()?this.__addGroupAriaReference(`aria-labelledby`,e,`label`):super.addToAriaLabelledBy(e,t)}addToAriaDescribedBy(e,t={}){let n=this.__formControlTarget();n?n.addToAriaDescribedBy(e,{...t,idPrefix:`field-${t.idPrefix??`description`}`}):this.fieldset||!this.__hasNativeLabelTarget()?this.__addGroupAriaReference(`aria-describedby`,e,t.idPrefix??`description`):super.addToAriaDescribedBy(e,t)}removeFromAriaLabelledBy(e){let t=this.__formControlTarget();t?t.removeFromAriaLabelledBy(e):this.fieldset||!this.__hasNativeLabelTarget()?this.__removeGroupAriaReference(`aria-labelledby`,e):super.removeFromAriaLabelledBy(e)}removeFromAriaDescribedBy(e){let t=this.__formControlTarget();t?t.removeFromAriaDescribedBy(e):this.fieldset||!this.__hasNativeLabelTarget()?this.__removeGroupAriaReference(`aria-describedby`,e):super.removeFromAriaDescribedBy(e)}render(){let e=I({"form-field":!0,[`form-field--${this.status}`]:!!this.status});return this.layout===`inline`?i`
        <div class=${e}>
          ${this._statusBadgeTemplate()}
          <div class="form-field__group-one">${this._labelTemplate()}</div>
          <div class="form-field__group-two">
            ${this._inputGroupTemplate()} ${this._helpTextTemplate()}
            ${this._feedbackTemplate()}
          </div>
        </div>
      `:i`
      <div class=${e}>
        ${this._statusBadgeTemplate()}
        <div class="form-field__group-one">${this._groupOneTemplate()}</div>
        <div class="form-field__group-two">${this._groupTwoTemplate()}</div>
      </div>
    `}_groupOneTemplate(){return i`
      ${this._labelTemplate()}
      ${this.instructionsPosition===`before`?this._helpTextTemplate():s}
    `}_groupTwoTemplate(){return i`
      ${this._inputGroupTemplate()}
      ${this.instructionsPosition===`after`?this._helpTextTemplate():s}
      ${this._feedbackTemplate()}
    `}_labelTemplate(){let t=this.__hasLabel,n=this.__hasSlot.test(`label-extra`),r=this.__hasSlot.test(`end-actions`),a=this.__hasSlot.test(`actions`)||r,o=n||a||this.readOnly&&!this.labelSrOnly||this.__hasSlot.test(`label-badge`)||this.__hasSlot.test(`heading-prefix`)||this.__hasSlot.test(`heading-suffix`);if(!t&&!o&&!this.readOnly)return i``;let c=a&&t&&!this.labelSrOnly,l=a?i`
          <div
            class=${I({"field-actions":!0,"field-actions--beside-label":c,"field-actions--fill":c&&r,"field-actions--after-text":c&&!this.__hasLabelDecorations})}
            part="actions"
            role="group"
            aria-label=${e(`Field actions`)}
          >
            <slot name="actions"></slot>
            <slot name="end-actions" class="field-actions__end"></slot>
          </div>
        `:i`<slot name="actions"></slot><slot name="end-actions"></slot>`,u=s;return t&&(u=this.labelSrOnly&&o?i`<span class="cp-visually-hidden"
              ><slot name="label"></slot
            ></span>`:i`<slot name="label"></slot>`),i`
      <div
        class=${I({"form-field__label":!0,"cp-visually-hidden":this.labelSrOnly&&!o})}
      >
        <slot name="heading-prefix"></slot>
        ${u}
        ${this.readOnly?i`<span
                class=${I({"read-only-badge":!0,"cp-visually-hidden":this.labelSrOnly&&o})}
                >${e(`Read Only`)}</span
              >`:s}
        <slot name="label-badge"></slot>
        ${c?l:s}
        ${n||a&&!c?i`<div class="flex-grow"></div>`:s}
        <slot name="label-extra"></slot>
        ${c?s:l}
        <slot name="heading-suffix"></slot>
      </div>
    `}_helpTextTemplate(){return this.__hasHelpText?this.instructionsSrOnly?i`<div class="cp-visually-hidden">${super._helpTextTemplate()}</div>`:super._helpTextTemplate():i``}_inputGroupTemplate(){let e={"input-group":!0,input:!0,[this._resolvedOrientation]:!0,errors:this.hasErrors,disabled:this.disabled};return i`
      <div class=${I(e)}>
        <div class="input-group__container">
          ${this._inputGroupInputTemplate()}
        </div>
        ${this._inputGroupAfterTemplate()}
      </div>
    `}_statusBadgeTemplate(){return this.status?i`
      <div
        class="form-field__status-indicator"
        title=${Ie(this.statusLabel)}
        aria-hidden="true"
      >
        <craft-visually-hidden>${this.statusLabel}</craft-visually-hidden>
      </div>
    `:s}get __hasLabel(){return this.label.trim()!==``}get __hasHelpText(){return this.helpText.trim()!==``}__lightChild(e){return Array.from(this.children).find(t=>t.slot===e)}__onLightDomChanged(){this.__enhanceSwappedInput(),this.__wireDescribedBy(),this.__syncFieldsetSemantics(),this.__syncHasErrors(),this.__syncLabelDecorations(),this.__syncHasMaxlength(),this.__syncControlWidth(),this.requestUpdate()}__wireDescribedBy(){let e=Array.from(this.children).filter(e=>e.slot===`after`&&`addToAriaDescribedBy`in e);for(let t of[`help-text`,`feedback`]){let n=this.__lightChild(t);if(n){if(t===`help-text`&&n.textContent.trim()===``&&n.childElementCount===0){this.removeFromAriaDescribedBy(n);for(let t of e)t.removeFromAriaDescribedBy(n)}else{this.addToAriaDescribedBy(n,{idPrefix:t});for(let r of e)r.addToAriaDescribedBy(n,{idPrefix:`field-${t}`})}}}}__enhanceSwappedInput(){let e=this._control;e&&e!==this.__enhancedInput&&(this.__enhancedInput=e,e.classList.add(`form-control`),e.id||=this._inputId,this.__formControlTarget()?this._labelNode&&this.addToAriaLabelledBy(this._labelNode):this._reflectAriaReferences())}__formControlTarget(){let e=this._control;return e&&`addToAriaLabelledBy`in e&&`addToAriaDescribedBy`in e?e:void 0}__hasNativeLabelTarget(){return!!this._control?.matches(`button, input, meter, output, progress, select, textarea`)}__addGroupAriaReference(e,t,n){t.id||=`${n}-${this._inputId}`;let r=new Set((this.getAttribute(e)??``).split(/\s+/).filter(Boolean));r.add(t.id),this.setAttribute(e,[...r].join(` `))}__removeGroupAriaReference(e,t){let n=(this.getAttribute(e)??``).split(/\s+/).filter(e=>e&&e!==t.id);n.length?this.setAttribute(e,n.join(` `)):this.removeAttribute(e)}__syncHasErrors(){let e=this.__lightChild(`feedback`);e&&(this.hasErrors=!!(e.childElementCount||e.textContent?.trim()))}__syncFieldsetSemantics(){let e=this._labelNode,t=this.__formControlTarget();this.fieldset||!t&&!this.__hasNativeLabelTarget()?(this.setAttribute(`role`,`group`),e&&(e.id||=`label-${this._inputId}`,this.setAttribute(`aria-labelledby`,e.id),e.removeAttribute(`for`))):(this.getAttribute(`role`)===`group`&&this.removeAttribute(`role`),this.removeAttribute(`aria-labelledby`),e&&t?e.removeAttribute(`for`):e&&this._control&&e.setAttribute(`for`,this._control.id||this._inputId))}get __hasLabelDecorations(){return!!this.label&&(this.required||this.translatable)}__syncLabelDecorations(){let t=this._labelNode;if(!t)return;for(let e of t.querySelectorAll(`[data-craft-field-decoration]`))e.remove();if(!this.label||!this.__hasLabelDecorations)return;let n=document.createElement(`span`);if(n.setAttribute(`data-craft-field-decoration`,``),Object.assign(n.style,{display:`inline-flex`,alignItems:`center`,gap:`var(--_heading-gap)`,marginInlineStart:`var(--_label-text-bearing)`}),t.append(n),this.required){let t=document.createElement(`craft-visually-hidden`);t.textContent=e(`Required`),t.setAttribute(`data-craft-field-decoration`,``);let r=document.createElement(`craft-icon`);r.setAttribute(`name`,`asterisk`),r.setAttribute(`data-craft-field-decoration`,``),r.setAttribute(`data-color`,`danger`),r.setAttribute(`aria-hidden`,`true`),n.append(t,r)}if(this.translatable){let e=document.createElement(`craft-info-icon`);e.icon=`language`,e.label=this.translationDescription,e.textContent=this.translationDescription,e.className=`t9n-indicator prevent-autofocus`,e.setAttribute(`data-craft-field-decoration`,``),e.addEventListener(`click`,e=>e.preventDefault()),n.append(e)}}};$.styles=[N,ai,_s],n([c({type:Boolean,reflect:!0})],$.prototype,`required`,void 0),n([c({type:Boolean,reflect:!0})],$.prototype,`translatable`,void 0),n([c({attribute:`translation-description`})],$.prototype,`translationDescription`,void 0),n([c({type:Boolean,reflect:!0})],$.prototype,`fieldset`,void 0),n([c({reflect:!0})],$.prototype,`status`,void 0),n([c({attribute:`status-label`})],$.prototype,`statusLabel`,void 0),n([c({reflect:!0})],$.prototype,`orientation`,void 0),n([c({type:Boolean,reflect:!0,attribute:`has-errors`})],$.prototype,`hasErrors`,void 0),n([c({reflect:!0})],$.prototype,`layout`,void 0),n([c({attribute:`instructions-position`})],$.prototype,`instructionsPosition`,void 0),n([c({type:Boolean,reflect:!0,attribute:`instructions-sr-only`})],$.prototype,`instructionsSrOnly`,void 0),n([c({type:String,reflect:!0})],$.prototype,`width`,void 0),customElements.get(`craft-field`)||customElements.define(`craft-field`,$);export{Xe as A,ue as B,pt as C,Ze as D,nt as E,Oe as F,re as G,ce as H,I,M as J,N as K,he as L,Ie as M,Pe as N,$e as O,Fe as P,ve as R,dt as S,at as T,oe as U,se as V,ne as W,A as X,j as Y,O as Z,oi as _,Oi as a,ft as b,Si as c,pi as d,ui as f,ri as g,ii as h,W as i,qe as j,Qe as k,Ei as l,ai as m,za as n,ki as o,si as p,te as q,ji as r,Di as s,J as t,_i as u,ni as v,mt as w,ht as x,cr as y,ge as z};