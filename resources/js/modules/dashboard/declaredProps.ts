import {camelize, type Component, type ComponentOptions} from 'vue';

type PropsOptions = ComponentOptions['props'];

function collect(definition: ComponentOptions, names: Set<string>): void {
  const props: PropsOptions = definition.props;
  const keys = Array.isArray(props) ? props : Object.keys(props ?? {});
  keys.forEach((key) => names.add(camelize(key)));

  if (definition.extends) collect(definition.extends, names);
  definition.mixins?.forEach((mixin: ComponentOptions) =>
    collect(mixin, names)
  );
}

function namesOf(definition: Component): ReadonlySet<string> | null {
  if (typeof definition === 'function' && !('props' in definition)) {
    return null;
  }

  const names = new Set<string>();
  collect(definition as ComponentOptions, names);

  return names;
}

/**
 * The names of the props a component declares, once it's loaded if it's an
 * async component that hasn't been yet. Null when they can't be known, such
 * as for a component that isn't registered, or a functional component that
 * declares none and so takes everything it's given as props.
 */
export function declaredProps(
  component: Component | string
): ReadonlySet<string> | null | Promise<ReadonlySet<string> | null> {
  if (typeof component === 'string') return null;

  const definition = component as ComponentOptions;
  if (!definition.__asyncLoader) return namesOf(definition);
  if (definition.__asyncResolved) {
    return namesOf(definition.__asyncResolved);
  }

  return definition.__asyncLoader().then(
    (loaded: Component) => namesOf(loaded),
    () => null
  );
}
