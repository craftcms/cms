// These tests run Garnish's fallback for environments without the Web
// Animations API, where fades finish synchronously. happy-dom 21 implements
// `element.animate`, but its animations never run to completion here, so
// remove it. Tests that exercise the animated path give an element its own
// fake `animate`.
delete (Element.prototype as Partial<Element>).animate;
