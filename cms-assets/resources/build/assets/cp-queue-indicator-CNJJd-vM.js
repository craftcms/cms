import{c as e,d as t,i as n,n as r,r as i}from"./decorators-DxurTT8g.js";import{t as a}from"./custom-element-DfQM5z2l.js";import{t as o}from"./types-BhhN8BHA.js";import"./progress.ts-CtM8aq3X.js";import{t as s}from"./queue-COcDm4GR.js";import{n as c}from"./url-B5pXyc7b.js";import{t as l}from"./decorate-B3KLIx2E.js";var u=class extends i{constructor(...e){super(...e),this.displayedJob=null,this.hasReservedJobs=!1,this.hasWaitingJobs=!1,this.iconOnly=!1,this.#e=s.getInstance(),this.#t=e=>{e instanceof CustomEvent&&(this.displayedJob=e.detail.displayedJob)}}static{this.styles=t`
    :host {
      display: contents;
    }

    :host(:not([visible])) {
      display: none;
    }

    /* Truncated to one line. Screen readers still read the whole description,
       and a collapsed nav's tooltip shows it all. Clipped only across: the nav
       item trims the label's box to its cap height, so clipping down too would
       cut off descenders. */
    :host(:not([icon-only])) .title {
      display: block;
      overflow: clip visible;
      text-overflow: ellipsis;
      white-space: nowrap;
    }

    .progress-label {
      display: block;
      font-size: 0.85em;
      opacity: 0.7;
    }
  `}#e;connectedCallback(){super.connectedCallback(),this.displayedJob||=this.#e.displayedJob,this.#e.addEventListener(`job-update`,this.#t)}disconnectedCallback(){super.disconnectedCallback(),this.#e.removeEventListener(`job-update`,this.#t)}updated(e){(e.has(`hasReservedJobs`)||e.has(`hasWaitingJobs`))&&this.#n(),e.has(`displayedJob`)&&this.#r()}#t;#n(){this.hasReservedJobs?this.#e.startTracking():this.hasWaitingJobs&&this.#e.runQueue()}#r(){this.displayedJob?this.setAttribute(`visible`,``):this.removeAttribute(`visible`)}get#i(){return this.displayedJob?this.displayedJob.status.value===o.Failed?100:this.displayedJob.progress??0:0}get#a(){return this.displayedJob?.status.value===o.Failed}get#o(){return this.#e.canAccessQueueManager?c(`utilities/queue-manager`):null}render(){if(!this.displayedJob)return n;let t=this.#o;return e`
      <!-- Collapsed, the job's details are only in the tooltip, so a row with
        no link is a button that keyboard users can focus to show it. -->
      <craft-nav-item
        .href=${t}
        ?icon-only=${this.iconOnly}
        ?button=${this.iconOnly&&!t}
      >
        <craft-progress
          slot="prefix"
          progress=${this.#i}
          ?failed=${this.#a}
          label=${this.displayedJob.description||`Queue`}
        ></craft-progress>
        <div class="label">
          <span class="title">${this.displayedJob.description}</span>
          ${this.displayedJob.progressLabel?e`<span class="progress-label"
                  >${this.displayedJob.progressLabel}</span
                >`:n}
        </div>
      </craft-nav-item>
    `}};l([r({type:Object,attribute:`displayed-job`})],u.prototype,`displayedJob`,void 0),l([r({type:Boolean,attribute:`has-reserved-jobs`})],u.prototype,`hasReservedJobs`,void 0),l([r({type:Boolean,attribute:`has-waiting-jobs`})],u.prototype,`hasWaitingJobs`,void 0),l([r({type:Boolean,reflect:!0,attribute:`icon-only`})],u.prototype,`iconOnly`,void 0),u=l([a(`cp-queue-indicator`)],u);var d=u;export{d as t};