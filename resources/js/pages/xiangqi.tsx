import Chess from './chess';
import type { ChessProps } from './chess';

export default function Xiangqi(props: ChessProps) {
    return <Chess {...props} variant="xiangqi" />;
}
