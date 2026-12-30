import lanternBackdrop from '../../../images/chess/lantern-study.jpg?url';
import moonBackdrop from '../../../images/chess/moon-pavilion.jpg?url';
import type { GraphicsPreferences } from '@/components/chess/graphics-preferences';

export function sceneBackdrop(backdrop: GraphicsPreferences['backdrop']) {
    const picture = {
        lantern: lanternBackdrop,
        moon: moonBackdrop,
        plain: undefined,
    }[backdrop];
    return picture ? `url("${picture}")` : 'none';
}
