import{n as e}from"./translate.ts-Bwy_d8K7.js";import{p as t}from"./cp-TD45o93j.js";import{t as n}from"./custom-element-DfQM5z2l.js";import{t as r}from"./query-Df4-SAIv.js";import{c as i,d as a,i as o,n as s,r as c}from"./decorators-DxurTT8g.js";import{a as l,i as u,n as d,t as f}from"./store-BnIN9o0-.js";import"./badge-indicator.ts-D_tLvCf8.js";import"./button.ts-BINoe4XH.js";import"./field-DautQ53o-DaR4BqUp.js";import"./popover.ts-BINoe4XH.js";import"./cp-notification-list-WXrdFI1i.js";import{t as p}from"./decorate-B3KLIx2E.js";var m=class extends c{static{this.styles=a`
    :host {
      display: contents;
    }

    .notification-trigger {
      --c-icon-size: var(--cp-chrome-icon-size, 1em);
      position: relative;
      margin-inline: -7.25px;
    }

    .notification-trigger__icon {
      translate: 0 1.5px;
    }

    .notification-trigger__icon--indicated {
      --c-badge-indicator-cutout-x: calc(100% - 2px);
      --c-badge-indicator-cutout-y: -2px;
      ${t}
    }

    .notification-trigger__icon--indicated:dir(rtl) {
      --c-badge-indicator-cutout-x: 2px;
    }

    .notification-trigger__badge {
      position: absolute;
      inset-block-start: 0;
      inset-inline-end: 2px;
    }

    craft-popover::part(popup) {
      width: min(26rem, calc(100vw - 2rem));
      max-width: none;
      max-height: none;
      overflow: hidden;
      /* Edged like the content pane, with a ring rather than a border. The
         outline shows in forced colors, which drop the shadow. */
      border: none;
      outline: 1px solid transparent;
      box-shadow:
        0 0 0 1px var(--c-color-neutral-border-quiet),
        var(--c-shadow-overlay);
    }

    .notification-header {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 1rem;
      padding-block: 0.75rem;
      padding-inline: 1rem;
    }

    .notification-heading {
      margin: 0;
      font-size: var(--c-text-md);
      font-weight: var(--font-weight-semibold);
    }

    cp-notification-list {
      max-height: min(34rem, calc(100vh - 8rem));
      overflow-y: auto;
      border-block-start: 1px solid var(--c-color-neutral-border-quiet);
    }
  `}set notifications(e){l(e)}get notifications(){return f()}#e;connectedCallback(){super.connectedCallback(),this.#e=u(()=>this.requestUpdate())}disconnectedCallback(){super.disconnectedCallback(),this.#e?.()}get#t(){return this.notifications.filter(e=>e.unread)}get#n(){return this.#t.length?e(`Notifications, {count} unread`,{count:this.#t.length}):e(`Notifications`)}async#r(){let e=d(this.#t.map(e=>e.id));await this.updateComplete,this.headingElement?.focus(),await e}render(){return this.notifications.length?i`
      <craft-popover placement="bottom-end" .distance=${4}>
        <craft-button
          slot="invoker"
          id="notification-trigger"
          class="notification-trigger"
          type="button"
          size="small"
          variant="plain"
          flush=${this.flush??o}
          icon
        >
          <span slot="prefix">
            <craft-icon
              class="notification-trigger__icon ${this.#t.length?`notification-trigger__icon--indicated`:``}"
              name="bell"
            ></craft-icon>
            ${this.#t.length?i`
                    <craft-badge-indicator
                      class="notification-trigger__badge"
                    ></craft-badge-indicator>
                  `:o}
          </span>
        </craft-button>

        <div slot="content">
          <header class="notification-header">
            <h2 class="notification-heading" tabindex="-1">
              ${e(`Notifications`)}
            </h2>
            ${this.#t.length?i`
                    <craft-button
                      type="button"
                      size="small"
                      variant="link"
                      @click=${()=>this.#r()}
                    >
                      ${e(`Mark all as read`)}
                    </craft-button>
                  `:o}
          </header>
          <cp-notification-list
            @cp-notification-navigate=${()=>void this.popoverElement?.hide()}
          ></cp-notification-list>
        </div>
      </craft-popover>
      <!-- Labels the icon-only button, as the Search button's tooltip does. -->
      <craft-tooltip for="notification-trigger" invoker-relation="label">
        ${this.#n}
      </craft-tooltip>
    `:o}};p([s({reflect:!0})],m.prototype,`flush`,void 0),p([s({type:Array,attribute:!1})],m.prototype,`notifications`,null),p([r(`craft-popover`)],m.prototype,`popoverElement`,void 0),p([r(`.notification-heading`)],m.prototype,`headingElement`,void 0),m=p([n(`cp-notification-center`)],m);var h=m;export{h as t};