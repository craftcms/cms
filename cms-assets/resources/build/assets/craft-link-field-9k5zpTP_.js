import{n as e}from"./translate.ts-Bwy_d8K7.js";import"./cp-TD45o93j.js";import{t}from"./custom-element-DfQM5z2l.js";import{t as n}from"./create-element-selector-modal-B4IWUq9s.js";import{r}from"./dom-DfFVUzrE.js";import{n as i,t as a}from"./useElementActionMenu-CfHeKi5B.js";import{Kn as o,Mn as s,Zn as c,gn as l}from"./vue.esm-bundler-lWR-joT2.js";import{t as u}from"./element-presentations-Cg4_w6m8.js";import{r as d,t as f}from"./chipMenu-CaEJ9t7Y.js";import{t as p}from"./open-image-editor-dialog-BrJgzkKj.js";import{B as m}from"./field-DautQ53o-DaR4BqUp.js";import"./chip.ts-CyI73gJz.js";import"./field.ts-BINoe4XH.js";import"./indicator.ts-D_tLvCf8.js";import"./pane.ts-D_tLvCf8.js";import"./popover.ts-BINoe4XH.js";import{a as h,c as g,i as _,n as v,r as y,t as b}from"./decorators-DxurTT8g.js";import{t as x}from"./decorate-B3KLIx2E.js";var S=class{constructor(e,t,n){this.host=e,this.query=t,this.elements=n,this.scope=null,this.presentations=null,this.version=o(0),this.lastKey=``,e.addController(this)}hostConnected(){if(this.scope)return;let e=()=>(this.version.value,this.elements());this.scope=s(!0),this.scope.run(()=>{this.presentations=u(this.query,e),l(()=>e().map(({id:e,siteId:t})=>this.get(e,t)),()=>this.host.requestUpdate())})}hostDisconnected(){queueMicrotask(()=>{this.host.isConnected||(this.scope?.stop(),this.scope=null,this.presentations=null)})}hostUpdate(){let e=JSON.stringify([this.query(),this.elements()]);e!==this.lastKey&&(this.lastKey=e,this.version.value++)}get(e,t){let n=this.presentations?.get(e,t);return n&&c(n)}seed(e,t,n){this.presentations?.seed(e,t,n)}async load(e){await this.presentations?.load(e)}},C={urlSuffix:``,target:``,title:``,class:``,id:``,rel:``,ariaLabel:``,download:!1,filename:``},w=[`type`,`value`,`label`,...Object.keys(C)],T=[`urlSuffix`,`target`,`title`,`class`,`id`,`rel`,`ariaLabel`,`download`],E=0,D=320;function O(e){return JSON.stringify(e)}var k=new Set([`previewFile`,`editImage`]);function A(e){return{id:e.id,siteId:Number(e.siteId)||null}}function j(e){return Object.keys(e).every(e=>[`id`,`label`,`siteId`].includes(e))}var M=class extends y{constructor(...t){super(...t),this.advancedFields=[],this.showLabelField=!1,this.types=[],this.modelValue=null,this.name=``,this.disabled=!1,this.live=!1,this.compact=!1,this.contextLabel=``,this.previewing=!1,this.defaultLabel=``,this.label=``,this.selectedElement=null,this.elementRemoved=!1,this.requestedChip=null,this.givenChips=new WeakSet,this.sentChips=new Set,this.presentations=new S(this,()=>({elementType:this.selectedType?.elementType??``,viewMode:`list`,thumbSize:`sm`}),()=>{let e=this.linkedElement();return e?[A(e)]:[]}),this.elementActionItems=i(),this.dispatchAction=a(),this.toActionItems=e=>this.elementActionItems(e).map((t,n)=>{let r=e[n];if(!r||r.type===`hr`||!k.has(r.behavior.type))return t;let{behavior:i,destructive:a}=r;return{...t,onClick:e=>void this.runDialogAction(()=>i.type===`editImage`?this.editImage(i):this.dispatchAction(i,a,e))}}),this.linkAttributes={...C},this.typeId=``,this.value=``,this.valueError=``,this.advancedPanelId=`craft-link-field-advanced-${++E}`,this.valueErrorId=`${this.advancedPanelId}-value-errors`,this.emittedValue=null,this.popoverContainer=null,this.draft=null,this.narrow=!1,this.popoverContent=`editor`,this.advancedOpen=!1,this.width=0,this.resizeObserver=new ResizeObserver(([e])=>{this.width=e?.contentRect.width??this.width,requestAnimationFrame(()=>this.syncWidth())}),this.suspended=!1,this.resuming=!1,this.restoreFocusTo=null,this.handleFocusOut=()=>{setTimeout(()=>this.syncWidth())},this.chipMenuProvider=()=>{let e=this.selectedType,t=this.chip;return e&&t?this.chipActions(e,t):[]},this.linkMenuProvider=()=>this.disabled?[]:[...this.modelType()?[this.editLinkAction()]:[],{icon:`remove`,label:e(`Remove link`),variant:`danger`,onClick:()=>void this.removeLink()}],this.openEditor=()=>{this.openPopover(`editor`)},this.toggleAdvanced=()=>{let e=this.editorPopover();e?.open&&this.popoverContent===`advanced`?e.hide():this.openPopover(`advanced`)},this.handlePopoverShow=e=>{e.target===this.editorPopover()&&!this.resuming&&(this.draft={...this.modelValue})},this.handlePopoverAfterShow=async e=>{e.target===this.editorPopover()&&(this.advancedOpen=this.popoverContent===`advanced`,this.resuming=!1,await this.updateComplete,this.restoreFocusTo?.isConnected?(this.restoreFocusTo.focus(),this.restoreFocusTo=null):(this.popoverContent===`advanced`?this.popoverContainer:this.popoverEditor())?.querySelector(`select, input, craft-input, craft-button`)?.focus())},this.handlePopoverAfterHide=async e=>{if(e.target!==this.editorPopover()||(this.advancedOpen=!1,this.suspended))return;await this.updateComplete;let t=document.activeElement;(!t||t===document.body||this.popoverContainer?.contains(t))&&(this.popoverContent===`advanced`?this.querySelector(`.craft-link-field__advanced-button`):this.actionMenuInvoker()??this.addLinkButton())?.focus(),this.syncWidth()},this.handleEditorApply=e=>{let{detail:t}=e;e.stopPropagation(),this.emittedValue=null,this.modelValue=t,this.dispatchEvent(new CustomEvent(`link-change`,{bubbles:!0,detail:{kind:`discrete`,value:t}})),this.editorPopover()?.hide()},this.suspendPopover=e=>{let{detail:t}=e;this.restoreFocusTo=t.restoreFocusTo??null,this.suspended=!0,t.waitUntil(this.editorPopover()?.hide()??Promise.resolve())},this.resumePopover=()=>{this.suspended=!1,this.resuming=!0,this.editorPopover()?.show()}}connectedCallback(){super.connectedCallback(),this.typeId||=this.types[0]?.id??``,this.live&&this.hasUpdated&&this.requestUpdate(),this.resizeObserver.observe(this),this.addEventListener(`focusout`,this.handleFocusOut)}disconnectedCallback(){super.disconnectedCallback(),this.resizeObserver.disconnect(),this.removeEventListener(`focusout`,this.handleFocusOut),this.popoverContainer?.remove(),this.popoverContainer=null}syncWidth(){let e=this.width>0&&this.width<D;e===this.narrow||this.isBeingEdited()||(this.narrow=e)}isBeingEdited(){let e=document.activeElement;return!!(this.editorPopover()?.open||e&&e!==this&&this.contains(e))}get showsChip(){return this.live&&(this.narrow||this.unavailable)}get unavailable(){return!!this.modelValue?.value&&!this.modelType()}updated(e){super.updated(e),this.live&&(this.popoverContainer||(this.popoverContainer=document.createElement(`div`),(this.closest(`body > *`)??document.body).append(this.popoverContainer)),h(this.renderPopover(),this.popoverContainer,{host:this}))}willUpdate(e){let t=e.has(`modelValue`),n=t&&this.isEcho(this.modelValue),r=t?this.modelValue?.element:null,i=!(!r||this.givenChips.has(r)||this.sentChips.has(O(r)));if(t&&!n){let e=this.modelValue??{};this.elementRemoved=!1,this.selectedElement=e.element??null,this.defaultLabel=e.defaultLabel??``,this.label=e.label??``,this.linkAttributes={urlSuffix:e.urlSuffix??``,target:e.target??``,title:e.title??``,class:e.class??``,id:e.id??``,rel:e.rel??``,ariaLabel:e.ariaLabel??``,download:!!e.download,filename:e.filename??``},this.typeId=e.type??``,this.value=e.value??``}this.typeId&&this.types.some(e=>e.id===this.typeId)||(this.typeId=this.types[0]?.id??``),r&&(i&&!j(r)&&this.presentations.seed([r],null,{replace:this.hasUpdated}),i&&this.sentChips.clear(),this.givenChips.add(r)),this.loadPlaceholderElement()}linkedElement(){let e=this.selectedType;return this.value&&e?.kind===`element`&&e.elementType?this.selectedElement:null}get chip(){let e=this.linkedElement();return e?this.presentations.get(e.id,e.siteId)??e:null}loadPlaceholderElement(){let e=this.chip;!e||!j(e)?this.requestedChip=null:e!==this.requestedChip&&(this.requestedChip=e,this.presentations.load([A(e)]).catch(()=>{}))}isEcho(e){let t=this.emittedValue;return!!(t&&e&&Object.keys(t).every(n=>n===`href`||n===`element`||e[n]===t[n]))}get selectedType(){return this.types.find(e=>e.id===this.typeId)}get showAdvancedFields(){return this.showLabelField||this.advancedFields.length>0}handleTypeChange(e){e.target instanceof HTMLSelectElement&&(this.typeId=e.target.value,this.value=``,this.elementRemoved=!1,this.defaultLabel=``,this.selectedElement=null,this.valueError=``,this.change(`discrete`))}handleValueChange(e){let t=e.currentTarget;this.value=t.value,this.valueError=``,this.defaultLabel=this.defaultLabelFor(this.normalizeTextValue(this.value)),this.change(`typing`)}handleLabelChange(e){this.label=e.currentTarget.value,this.change(`typing`)}handleAttributeInput(e){return t=>{this.linkAttributes={...this.linkAttributes,[e]:t.currentTarget.value},this.change(`typing`)}}handleSwitch(e){return t=>{let{checked:n}=t.currentTarget;this.linkAttributes={...this.linkAttributes,...e(n)},this.change(`discrete`)}}async chooseElement(t){let r=this.selectedType;if(!r?.elementType||!r.refHandle)return;let i={...r.elementSelectConfig};delete i.elementType,delete i.limit,delete i.single,await this.dispatchElementSelectStartEvent(t);let a=null,o=await n(r.elementType,{...i,hideOnSelect:!0,modalTitle:e(`Choose {type}`,{type:r.label}),multiSelect:!1,triggerElement:()=>this.actionMenuInvoker()??t,onHandoff:e=>{a=e},onSelect:e=>{let[t]=e;t?.id&&(this.value=`{${r.refHandle}:${t.id}@${t.siteId}:url}`,this.elementRemoved=!1,this.defaultLabel=String(t.label||``),this.selectedElement={id:t.id,label:this.defaultLabel,siteId:t.siteId},this.valueError=``,this.change(`discrete`))}});o.on(`close`,()=>{let e=()=>this.dispatchElementSelectEvent(`element-select-end`);a?a.then(e):e(),o.destroy()})}async removeElement(){if(this.showsChip)return this.removeLink();this.value=``,this.defaultLabel=``,this.selectedElement=null,this.elementRemoved=!!this.modelValue?.value,this.change(`discrete`),await this.updateComplete,this.querySelector(`.craft-link-field__element > craft-button`)?.focus()}async editElement(e,t){if(this.previewing)return;let n=this.actionMenuInvoker();await this.dispatchElementSelectStartEvent(n),await d(t,e.elementType,{opener:n,onSaved:({data:n})=>this.replaceAsset(e,t,n?.replacedAssetId,n?.newAssetId),onClosed:()=>this.dispatchElementSelectEvent(`element-select-end`)})||this.dispatchElementSelectEvent(`element-select-end`)}replaceAsset(e,t,n,r){if(this.disabled||this.typeId!==e.id||this.selectedElement?.id!==t.id)return;let i=Number(n),a=Number(r),o=this.value.replace(/^\{(\w+):\d+/,`{$1:${a}`);i===t.id&&Number.isInteger(a)&&a>0&&o!==this.value&&(this.value=o,this.selectedElement={id:a,label:this.defaultLabel,siteId:t.siteId},this.change(`discrete`))}editImage(e){let t=this.selectedType,n=this.chip;return p(e.settings,r=>{t&&n&&r.newAssetId&&this.replaceAsset(t,n,e.assetId,r.newAssetId)}).then(({closed:e})=>e)}async runDialogAction(e){await this.dispatchElementSelectStartEvent(this.actionMenuInvoker());try{await e()}catch(e){console.error(e)}this.isConnected&&this.dispatchElementSelectEvent(`element-select-end`)}handleChipDoubleClick(e,t){let n=this.chip;n?.canEdit!==!0||r(t,t.currentTarget)||this.editElement(e,n)}async removeLink(){this.value=``,this.label=``,this.defaultLabel=``,this.selectedElement=null,this.linkAttributes={...C};let e={...C,type:this.modelValue?.type??``,value:``,label:``,defaultLabel:``,element:null,href:``};this.emittedValue=e,this.modelValue=e,this.dispatchEvent(new CustomEvent(`link-change`,{bubbles:!0,detail:{kind:`discrete`,value:e}})),await this.updateComplete,this.addLinkButton()?.focus()}addLinkButton(){return this.querySelector(`.craft-link-field__add`)}actionMenuInvoker(){return this.querySelector(`.craft-link-field__chip craft-action-menu > [slot="invoker"]`)}chipActions(t,n){return f(n,{elementType:t.elementType??``,elementDisplayName:t.label,editable:!this.disabled,toActionItems:this.toActionItems},{edit:this.previewing?void 0:{label:e(`Edit {type}`,{type:t.label}),open:()=>void this.editElement(t,n)},replace:()=>void this.chooseElement(this.actionMenuInvoker()),remove:()=>void this.removeElement(),fieldActions:this.showsChip?[this.editLinkAction()]:[],removeLabel:this.showsChip?e(`Remove link`):void 0})}editLinkAction(){return{icon:`link`,label:e(`Edit link`),onClick:this.openEditor}}async dispatchElementSelectStartEvent(e){let t=[];this.dispatchEvent(new CustomEvent(`element-select-start`,{bubbles:!0,detail:{restoreFocusTo:e??void 0,waitUntil:e=>t.push(e)}})),await Promise.all(t)}dispatchElementSelectEvent(e){this.dispatchEvent(new CustomEvent(e,{bubbles:!0}))}normalizeTextValue(e){let t=this.selectedType;if(e=e.trim(),!e||t?.kind!==`text`||this.validateTextValue(e))return e;let n=`${t.prefixes?.[0]??``}${e}`;return this.validateTextValue(n)?n:e}normalizeUrlSuffix(e){return e=e.trim(),!e||e.startsWith(`#`)||e.startsWith(`?`)?e:`?${e}`}renderTextDestination(e,t){return e===`url`||e===`email`?t.replaceAll(` `,`+`):e===`sms`?this.renderSmsDestination(t):e===`tel`?t.replaceAll(` `,`-`):t}renderSmsDestination(e){let[,t=``,n=``]=e.match(/^([^?&]*)(?:[?&]+(.*))?$/)??[];return(n?`${t}&${n.replaceAll(` `,`%20`)}`:t).replaceAll(` `,`-`)}validateTextValue(e){let t=this.selectedType?.pattern;if(!t)return!0;try{return new RegExp(t,`i`).test(e)}catch{return!0}}defaultLabelFor(e){let t=this.selectedType;if(!e||t?.kind!==`text`)return this.chip?.label||this.defaultLabel;let n=e;for(let e of t.prefixes??[])n.toLowerCase().startsWith(e.toLowerCase())&&(n=n.slice(e.length));return/^[^/]+\/$/.test(n)?n.slice(0,-1):n}currentValue(){let e=this.selectedType;if(!e)return null;let t=e.kind===`text`?this.normalizeTextValue(this.value):this.value,n=this.normalizeUrlSuffix(this.linkAttributes.urlSuffix),r=e.kind===`text`?this.renderTextDestination(e.id,t):t,i=e.kind===`element`?this.chip:null;return i&&this.sentChips.add(O(i)),{...this.linkAttributes,defaultLabel:this.defaultLabelFor(t),element:i,href:t?`${r}${n}`:``,label:this.label.trim(),title:this.linkAttributes.title.trim(),type:e.id,urlSuffix:n,value:t}}change(e){if(!this.live)return;let t=this.currentValue();t&&(this.emittedValue=t,this.modelValue=t,this.dispatchEvent(new CustomEvent(`link-change`,{bubbles:!0,detail:{kind:e,value:t}})))}apply(){let t=this.selectedType,n=this.currentValue();t&&n&&(!n.value&&!this.elementRemoved?this.valueError=e(`{attribute} cannot be blank.`,{attribute:t.label}):t.kind===`text`&&!this.validateTextValue(n.value)?this.valueError=e(`{attribute} is invalid.`,{attribute:t.label}):(this.valueError=``,this.modelValue=n,this.dispatchEvent(new CustomEvent(`apply`,{bubbles:!0,detail:n}))))}renderLabel(e){return g`<span slot="label" class=${this.compact?`sr-only`:_}
      >${e}</span
    >`}renderTypeSelect(){return this.types.length<2?_:g`
      <craft-field>
        ${this.renderLabel(e(`Link Type`))}
        <craft-select
          slot="input"
          .value=${this.typeId}
          .disabled=${this.disabled}
        >
          <select
            slot="input"
            .value=${this.typeId}
            @change=${this.handleTypeChange}
          >
            ${this.types.map(e=>g`<option value=${e.id}>${e.label}</option>`)}
          </select>
        </craft-select>
      </craft-field>
    `}renderSelectedElement(t,n,r=`small`){let i=n.label||this.defaultLabel,a=n.status,o=this.chipActions(t,n).length>0;return g`
      <craft-chip
        size=${r}
        class="craft-link-field__chip"
        data-color=${n.color??_}
        ?show-status=${!!a}
        ?show-thumb=${!!n.thumbHtml}
        @dblclick=${e=>this.handleChipDoubleClick(t,e)}
      >
        ${n.thumbHtml?g`<div slot="thumbnail" class="flex">
                ${m(n.thumbHtml)}
              </div>`:_}
        ${a?g`<div slot="status">
                ${a.draft?g`<craft-icon
                        name="scribble"
                        label=${`${e(`Status:`)} ${a.label}`}
                      ></craft-icon>`:g`<craft-indicator
                        fill=${a.fill}
                        shape=${a.shape??_}
                        label=${`${e(`Status:`)} ${a.label}`}
                      ></craft-indicator>`}
              </div>`:_}
        <craft-truncate>${i}</craft-truncate>
        ${o?g`<div slot="suffix" class="flex items-center">
                <craft-action-menu
                  label=${this.buttonName(e(`Actions`))}
                  .actions=${this.chipMenuProvider}
                ></craft-action-menu>
              </div>`:_}
      </craft-chip>
    `}renderTypeInput(){let t=this.selectedType;if(!t)return _;if(t.kind===`element`)return g`
        <craft-field>
          ${this.renderLabel(t.label)}
          <div slot="input" class="craft-link-field__element">
            ${this.chip?this.renderSelectedElement(t,this.chip):g`<craft-button
                    type="button"
                    variant="dashed"
                    icon="plus"
                    ?disabled=${this.disabled}
                    aria-describedby=${this.valueError?this.valueErrorId:_}
                    aria-invalid=${this.valueError?`true`:_}
                    @click=${e=>void this.chooseElement(e.currentTarget)}
                  >
                    ${e(`Choose`)}
                  </craft-button>`}
          </div>
          ${this.renderValueError(`feedback`)}
        </craft-field>
      `;let n=t.inputAttributes?.type??`text`,r=t.inputAttributes?.inputmode??void 0;return g`
      <craft-field>
        ${this.renderLabel(t.label)}
        <craft-input
          slot="input"
          data-link-value
          type=${n}
          inputmode=${r??_}
          ?invalid=${!!this.valueError}
          .value=${this.value}
          .disabled=${this.disabled}
          @input=${this.handleValueChange}
        ></craft-input>
        ${this.renderValueError(`feedback`)}
      </craft-field>
    `}renderValueError(t){return this.valueError?g`
      <ul id=${this.valueErrorId} class="errors" slot=${t??_}>
        <li>
          <span class="sr-only">${e(`Error:`)}</span>
          ${this.valueError}
        </li>
      </ul>
    `:_}renderTextAttribute(e,t,n={}){return g`
      <craft-input
        label=${t}
        help-text=${n.helpText??_}
        placeholder=${n.placeholder??_}
        type="text"
        ?monospace=${n.code}
        .value=${this.linkAttributes[e]??``}
        .disabled=${this.disabled}
        @input=${this.handleAttributeInput(e)}
      ></craft-input>
    `}renderAdvancedField(t){let n=e(`Separate multiple values with spaces.`);switch(t){case`urlSuffix`:return this.renderTextAttribute(`urlSuffix`,e(`URL Suffix`),{helpText:e(`Query params (e.g. {ex1}) or a URI fragment (e.g. {ex2}) that should be appended to the URL.`,{ex1:`?p1=foo&p2=bar`,ex2:`#anchor`})});case`target`:return g`
          <craft-switch
            label=${e(`Open in a new tab`)}
            .checked=${this.linkAttributes.target===`_blank`}
            .disabled=${this.disabled}
            @change=${this.handleSwitch(e=>({target:e?`_blank`:``}))}
          ></craft-switch>
        `;case`title`:return this.renderTextAttribute(`title`,e(`Title Text`));case`class`:return this.renderTextAttribute(`class`,e(`Class Name`),{helpText:n,code:!0});case`id`:return this.renderTextAttribute(`id`,e(`ID`),{code:!0});case`rel`:return this.renderTextAttribute(`rel`,e(`Relation ({ex})`,{ex:`rel`}),{helpText:n,code:!0});case`ariaLabel`:return this.renderTextAttribute(`ariaLabel`,e(`ARIA Label`));case`download`:return g`
          <craft-switch
            label=${e(`Download`)}
            .checked=${this.linkAttributes.download}
            .disabled=${this.disabled}
            @change=${this.handleSwitch(e=>({download:e}))}
          ></craft-switch>
          ${this.linkAttributes.download?this.renderTextAttribute(`filename`,e(`Filename`)):_}
        `}}renderAdvancedFields(){return this.showAdvancedFields?g`
      <craft-disclosure id=${this.advancedPanelId} size="small">
        <craft-button
          slot="invoker"
          type="button"
          variant="plain"
          size="small"
          flush
          icon="chevron-right"
          icon-position="suffix"
        >
          ${e(`Advanced`)}
        </craft-button>
        ${this.renderAdvancedFieldGroup(`content`)}
      </craft-disclosure>
    `:_}renderAdvancedFieldGroup(t){let n=this.advancedFields.filter(e=>T.includes(e));return g`
      <craft-field-group slot=${t??_}>
        ${this.showLabelField?g`
                <craft-input
                  label=${e(`Label`)}
                  type="text"
                  placeholder=${this.chip?.label||this.defaultLabel||_}
                  .value=${this.label}
                  .disabled=${this.disabled}
                  @input=${this.handleLabelChange}
                ></craft-input>
              `:_}
        ${n.map(e=>this.renderAdvancedField(e))}
      </craft-field-group>
    `}renderHiddenInputs(){return this.name?w.map(e=>{let t=this.modelValue?.[e];return g`
        <input
          type="hidden"
          name=${`${this.name}[${e}]`}
          .value=${typeof t==`boolean`?t?`1`:``:t??``}
          ?disabled=${this.disabled}
        />
      `}):_}modelType(){return this.types.find(e=>e.id===this.modelValue?.type)}buttonName(t){return this.contextLabel?e(`{action}, {cell}`,{action:t,cell:this.contextLabel}):t}async openPopover(e){this.popoverContent=e,await this.updateComplete,await this.editorPopover()?.show()}popoverAnchor(){return this.querySelector(this.popoverContent===`advanced`?`.craft-link-field__advanced-button`:`.craft-link-field--compact`)??void 0}editorPopover(){return this.popoverContainer?.querySelector(`:scope > craft-popover`)??null}popoverEditor(){return this.popoverContainer?.querySelector(`craft-link-field`)??null}renderCompact(){let t=this.modelValue,n=this.modelType();if(!t?.value)return g`
        <div class="craft-link-field--compact">
          <craft-button
            class="craft-link-field__add"
            type="button"
            size="small"
            variant="dashed"
            icon="plus"
            ?disabled=${this.disabled}
            aria-label=${this.contextLabel?this.buttonName(e(`Add link`)):_}
            @click=${this.openEditor}
          >
            ${e(`Add link`)}
          </craft-button>
        </div>
      `;let r=n?.kind===`element`?this.chip:null,i=t.label||t.defaultLabel||t.value;return g`
      <div class="craft-link-field--compact">
        ${n&&r?this.renderSelectedElement(n,r,`xsmall`):g`
                <craft-chip size="xsmall" class="craft-link-field__chip">
                  <craft-truncate>${i}</craft-truncate>
                  ${this.disabled?_:g`<div slot="suffix" class="flex items-center">
                          <craft-action-menu
                            label=${this.buttonName(e(`Actions`))}
                            .actions=${this.linkMenuProvider}
                          ></craft-action-menu>
                        </div>`}
                </craft-chip>
              `}
        ${n?_:g`<p class="craft-link-field__note">
                ${e(`This link type is no longer available.`)}
              </p>`}
      </div>
    `}renderPopover(){return this.popoverContent===`advanced`&&!this.showsChip?g`
        <craft-popover
          class="craft-link-popover"
          .anchor=${this.popoverAnchor()}
          manual
          without-invoker-aria
          placement="bottom-end"
          @craft-after-show=${this.handlePopoverAfterShow}
          @craft-after-hide=${this.handlePopoverAfterHide}
        >
          <div slot="content-body">${this.renderAdvancedFieldGroup()}</div>
        </craft-popover>
      `:g`
      <craft-popover
        class="craft-link-popover"
        .anchor=${this.popoverAnchor()}
        manual
        without-invoker-aria
        placement="bottom-start"
        @craft-show=${this.handlePopoverShow}
        @craft-after-show=${this.handlePopoverAfterShow}
        @craft-after-hide=${this.handlePopoverAfterHide}
      >
        <div slot="content-body">
          <craft-link-field
            .types=${this.types}
            .modelValue=${this.draft}
            .showLabelField=${this.showLabelField}
            .advancedFields=${this.advancedFields}
            .disabled=${this.disabled}
            .previewing=${this.previewing}
            @apply=${this.handleEditorApply}
            @element-select-start=${this.suspendPopover}
            @element-select-end=${this.resumePopover}
          ></craft-link-field>
        </div>
        <div slot="content-footer">
          <craft-button
            type="button"
            variant="plain"
            size="small"
            @click=${()=>void this.editorPopover()?.hide()}
          >
            ${e(`Cancel`)}
          </craft-button>
          <craft-button
            type="button"
            variant="primary"
            size="small"
            @click=${()=>this.popoverEditor()?.apply()}
          >
            ${e(`Apply`)}
          </craft-button>
        </div>
      </craft-popover>
    `}renderAdvancedButton(){return this.showAdvancedFields?g`
      <div class="craft-link-field__advanced">
        <craft-button
          class="craft-link-field__advanced-button"
          type="button"
          variant="plain"
          size="small"
          icon="gear"
          aria-label=${this.buttonName(e(`Advanced`))}
          aria-expanded=${this.advancedOpen?`true`:`false`}
          @click=${this.toggleAdvanced}
        ></craft-button>
      </div>
    `:_}render(){if(this.showsChip)return g`${this.renderCompact()}${this.renderHiddenInputs()}`;let e=g`
      <div class="craft-link-field">
        <div class="craft-link-field__destination">
          ${this.renderTypeSelect()} ${this.renderTypeInput()}
          ${this.compact?this.renderAdvancedButton():_}
        </div>
        ${this.compact?_:this.renderAdvancedFields()}
      </div>
    `;return g`
      ${this.live&&!this.compact&&this.showAdvancedFields?g`<craft-pane
              class="craft-link-field__pane"
              appearance="outline"
              padding="lg"
              >${e}</craft-pane
            >`:e}
      ${this.renderHiddenInputs()}
    `}createRenderRoot(){return this}};x([v({attribute:`advanced-fields`,type:Array})],M.prototype,`advancedFields`,void 0),x([v({attribute:`show-label-field`,type:Boolean})],M.prototype,`showLabelField`,void 0),x([v({type:Array})],M.prototype,`types`,void 0),x([v({attribute:`model-value`,type:Object})],M.prototype,`modelValue`,void 0),x([v()],M.prototype,`name`,void 0),x([v({reflect:!0,type:Boolean})],M.prototype,`disabled`,void 0),x([v({reflect:!0,type:Boolean})],M.prototype,`live`,void 0),x([v({reflect:!0,type:Boolean})],M.prototype,`compact`,void 0),x([v({attribute:`context-label`})],M.prototype,`contextLabel`,void 0),x([v({type:Boolean})],M.prototype,`previewing`,void 0),x([b()],M.prototype,`defaultLabel`,void 0),x([b()],M.prototype,`label`,void 0),x([b()],M.prototype,`selectedElement`,void 0),x([b()],M.prototype,`linkAttributes`,void 0),x([b()],M.prototype,`typeId`,void 0),x([b()],M.prototype,`value`,void 0),x([b()],M.prototype,`valueError`,void 0),x([b()],M.prototype,`draft`,void 0),x([b()],M.prototype,`narrow`,void 0),x([b()],M.prototype,`popoverContent`,void 0),x([b()],M.prototype,`advancedOpen`,void 0),M=x([t(`craft-link-field`)],M);