import {CodeEditor} from './code-editor-global';
import {registerCraftGlobals} from '@/common/craft-global';

// `new Craft.CodeEditor(textarea, {language: 'json'})`, for legacy scripts and
// plugins. Plain modern ES class — nothing subclasses it via `.extend()`.
registerCraftGlobals({CodeEditor});
