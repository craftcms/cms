import{n as e}from"./translate.ts-Bwy_d8K7.js";import{c as t,i as n,n as r,r as i,t as a}from"./decorators-DxurTT8g.js";import"./cp-TD45o93j.js";import{t as o}from"./login-form.styles-DqPKQEdm.js";import{t as s}from"./decorate-B3KLIx2E.js";var c=class extends i{constructor(...e){super(...e),this.action=``,this.uid=``,this.code=``,this.initialError=``,this._busy=!1}static{this.styles=[o]}#e(){this._busy=!0}render(){return t`
      <craft-pane>
        <form
          class="auth-form"
          method="post"
          action="${this.action}"
          accept-charset="UTF-8"
          @submit="${this.#e}"
        >
          <input type="hidden" name="uid" value="${this.uid}" />
          <input type="hidden" name="code" value="${this.code}" />

          <h2 class="auth-form__heading">${e(`Verify your email address`)}</h2>

          <div class="auth-form__actions">
            <craft-button
              type="submit"
              variant="primary"
              ?loading="${this._busy}"
              style="width: 100%"
            >
              ${e(`Verify`)}
            </craft-button>
          </div>
        </form>

        ${this.initialError?t`<craft-callout class="auth-form__error" variant="danger"
                >${this.initialError}</craft-callout
              >`:n}
      </craft-pane>
    `}};s([r()],c.prototype,`action`,void 0),s([r()],c.prototype,`uid`,void 0),s([r()],c.prototype,`code`,void 0),s([r({attribute:`initial-error`})],c.prototype,`initialError`,void 0),s([a()],c.prototype,`_busy`,void 0),customElements.get(`craft-verify-email-form`)||customElements.define(`craft-verify-email-form`,c);