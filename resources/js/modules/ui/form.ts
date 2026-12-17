import type {InjectionKey, Ref} from 'vue';

/** The `Form` node a button is in. See `Nodes\Form`. */
export type UiFormContext = {
  processing: Readonly<Ref<boolean>>;
  submit(): void;
};

export const UiFormKey: InjectionKey<UiFormContext> = Symbol('UiForm');
