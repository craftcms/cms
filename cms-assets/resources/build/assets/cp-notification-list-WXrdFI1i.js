import{n as e}from"./translate.ts-Bwy_d8K7.js";import"./cp-TD45o93j.js";import{t}from"./custom-element-DfQM5z2l.js";import{B as n}from"./field-DautQ53o-DaR4BqUp.js";import{c as r,d as i,i as a,r as o}from"./decorators-DxurTT8g.js";import{i as s,n as c,r as l,t as u}from"./store-BnIN9o0-.js";import"./badge-indicator.ts-D_tLvCf8.js";import"./button.ts-BINoe4XH.js";import{t as d}from"./decorate-B3KLIx2E.js";var f=class extends o{static{this.styles=i`
    :host {
      display: block;
    }

    /* Padding rather than a gap, so the command palette can trim it through the item parts. */
    .notification-item {
      position: relative;
      display: block;
      padding-block: calc(var(--c-spacing) * 1.5);
      padding-inline: var(--c-spacing-lg);
    }

    .notification-item:first-child {
      padding-block-start: calc(var(--c-spacing) * 3);
    }

    .notification-item:last-child {
      padding-block-end: calc(var(--c-spacing) * 3);
    }

    .notification-item--read {
      opacity: 0.7;
    }

    .notification-item:has(.notification-card-link):hover:not(
        :has(craft-button:hover)
      ) {
      background-color: color-mix(in oklab, currentColor 5%, transparent);

      .notification-title {
        text-decoration-line: underline;
      }
    }

    .notification-card-link {
      position: absolute;
      z-index: 1;
      inset: 0;
    }

    .notification-thumbnail img {
      width: 100%;
      height: 100%;
      object-fit: cover;
    }

    .notification-title-row {
      display: flex;
      align-items: center;
      gap: 0.5rem;
    }

    .notification-title {
      min-width: 0;
      margin: 0;
      font-size: var(--c-text-base);
      font-weight: var(--font-weight-semibold);
      line-height: 1.25;
    }

    .notification-message {
      position: relative;
      color: var(--c-text-default);
    }

    .notification-message a {
      position: relative;
      z-index: 2;
    }

    .notification-message p {
      margin: 0;
    }

    .notification-meta {
      display: flex;
      flex-wrap: wrap;
      align-items: center;
      gap: var(--c-spacing-sm);
      margin-block-start: var(--c-spacing-xs);
    }

    .notification-mark-read {
      position: relative;
      z-index: 2;
      font-size: inherit;
    }

    .notification-actions {
      position: relative;
      z-index: 2;
      display: flex;
      flex-wrap: wrap;
      gap: var(--c-spacing-md);
      margin-block-start: var(--c-spacing-md);
    }
  `}#e;connectedCallback(){super.connectedCallback(),this.#e=s(()=>this.requestUpdate())}disconnectedCallback(){super.disconnectedCallback(),this.#e?.()}async#t(e,t){let n=c(e);await this.updateComplete,t()?.focus(),await n}#n(e,t){return e.button!==0||e.metaKey||e.ctrlKey||e.shiftKey||e.altKey||t.target!==``&&t.target!==`_self`}async#r(e,t){let n=t.composedPath().find(e=>e instanceof HTMLAnchorElement);if(n){if(this.#n(t,n))e.unread&&c([e.id]);else{t.preventDefault();try{await c([e.id])}finally{this.dispatchEvent(new CustomEvent(`cp-notification-navigate`,{bubbles:!0,composed:!0,cancelable:!0,detail:{url:n.href}}))&&l(n.href)}}}}#i(t,i){return r`
      <article
        part=${i?`item first-item`:`item`}
        class="notification-item ${t.unread?``:`notification-item--read`}"
        role="listitem"
        @click=${e=>this.#r(t,e)}
      >
        ${t.url?r`
                <a
                  class="notification-card-link"
                  href=${t.url}
                  aria-label=${t.title??e(`Open notification`)}
                ></a>
              `:a}
        <craft-media-item
          icon=${t.image?a:t.icon??`bell`}
        >
          ${t.image?r`
                  <craft-thumbnail
                    slot="thumbnail"
                    class="notification-thumbnail"
                  >
                    <img
                      src=${t.image}
                      alt=${t.imageAlt??``}
                    />
                  </craft-thumbnail>
                `:a}
          <div slot="heading" class="notification-title-row">
            ${t.title?r`<h3 class="notification-title">
                    ${t.title}
                  </h3>`:a}
            ${t.unread?r`
                    <craft-badge-indicator
                      alt-text=${e(`Unread`)}
                    ></craft-badge-indicator>
                  `:a}
          </div>

          <div class="notification-message">
            ${n(t.messageHtml)}
          </div>

          <div class="notification-meta">
            ${t.byline?r`
                    <span>${t.byline}</span>
                    <span aria-hidden="true">·</span>
                  `:a}
            <time datetime=${t.createdAt}
              >${t.createdAtLabel}</time
            >
            ${t.unread?r`
                    <span aria-hidden="true">·</span>
                    <craft-button
                      class="notification-mark-read"
                      type="button"
                      size="small"
                      variant="link"
                      @click=${e=>{e.stopPropagation();let n=e.currentTarget.closest(`article`);this.#t([t.id],()=>n?.querySelector(`.notification-card-link`))}}
                    >
                      ${e(`Mark as read`)}
                    </craft-button>
                  `:a}
          </div>

          ${t.buttons.length?r`
                  <div class="notification-actions">
                    ${t.buttons.map(e=>r`
                        <craft-button
                          .href=${e.url}
                          .target=${e.target}
                          .icon=${e.icon}
                          variant=${e.variant}
                          size="small"
                        >
                          ${e.label}
                        </craft-button>
                      `)}
                  </div>
                `:a}
        </craft-media-item>
      </article>
    `}render(){return r`
      <div role="list">
        ${u().map((e,t)=>this.#i(e,t===0))}
      </div>
    `}};f=d([t(`cp-notification-list`)],f);