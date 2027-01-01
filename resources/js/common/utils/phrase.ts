const marker = '\u{E000}';

/**
 * A placeholder for a part of a translated phrase that `TranslatedPhrase`
 * fills from the slot of the same name, such as a date marked with its own
 * language: `t('Published {date}', {date: phrasePart('date')})`.
 */
export function phrasePart(name: string): string {
  return `${marker}${name}${marker}`;
}

/**
 * A translated phrase split into its text and the names of the parts put in
 * with `phrasePart()`: text at even indexes, part names at odd ones.
 */
export function splitPhrase(text: string): string[] {
  return text.split(new RegExp(`${marker}(\\w+)${marker}`, 'u'));
}
