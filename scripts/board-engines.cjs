const { createServer } = require('node:net');
const { lstatSync, unlinkSync } = require('node:fs');

// One local process shares the Node runtime and keeps both WASM engines loaded.
// Every turn is a separate UCI search from a full server-supplied position.
async function load(game) {
    const chess = game === 'chess';
    const engine = chess
        ? await require('stockfish')('lite-single')
        : await require('./xiangqi-engine.cjs')();
    const send = (text) =>
        chess ? engine.sendCommand(text) : engine.postMessage(text);
    let active;
    let output;
    let timer;
    const waiting = [];
    const ready = new Promise((resolve) => {
        function receive(line) {
            if (line === 'readyok') resolve();
            if (!active) return;
            if (line.startsWith('info depth ') && line.includes(' multipv ')) {
                output = (output + line + '\n').slice(-32768);
            }
            if (line.startsWith('bestmove ')) {
                clearTimeout(timer);
                active.end(output + line + '\n');
                active = undefined;
                setImmediate(runNext);
            }
        }
        if (chess) engine.listener = receive;
        else engine.addMessageListener(receive);
        send('uci');
        send('setoption name Hash value 4');
        send('isready');
    });
    await ready;
    console.log(game + ' engine ready');
    function runNext() {
        if (active || !waiting.length) return;
        const { socket, position, lines, deadline } = waiting.shift();
        if (socket.destroyed || Date.now() > deadline) {
            socket.end();
            setImmediate(runNext);
            return;
        }
        active = socket;
        output = '';
        timer = setTimeout(() => {
            console.error(game + ' engine stalled, restarting worker');
            process.exit(1);
        }, 3000);
        send('ucinewgame');
        send('setoption name MultiPV value ' + lines);
        send(position);
        send(chess ? 'go movetime 490' : 'go movetime 550');
    }
    return (socket, position, lines, deadline) => {
        // Three PHP workers can submit simultaneous turns. Keep full searches
        // for the waiting players, with one active board per engine.
        if (waiting.length >= 2) return socket.end();
        waiting.push({ socket, position, lines, deadline });
        runNext();
    };
}

async function main() {
    const path = process.env.GAME_ENGINE_SOCKET;
    process.umask(0o077);
    if (lstatSync(path, { throwIfNoEntry: false })?.isSocket())
        unlinkSync(path);
    const engines = new Map();
    const server = createServer((socket) => {
        socket.on('error', () => socket.destroy());
        socket.setTimeout(2000, () => socket.destroy());
        let data = '';
        function read(chunk) {
            data += chunk;
            if (data.length > 512) return socket.destroy();
            if (!data.includes('\n')) return;
            socket.off('data', read);
            const request =
                /^(chess|xiangqi) ([13]) (\d+) (position fen [a-zA-Z0-9/ -]+)\n$/.exec(
                    data,
                );
            if (
                !request ||
                !engines.has(request[1]) ||
                Date.now() > Number(request[3])
            ) {
                return socket.end();
            }
            engines.get(request[1])(
                socket,
                request[4],
                request[2],
                Number(request[3]),
            );
        }
        socket.on('data', read);
    });
    server.maxConnections = 4;
    server.listen(path);
    for (const game of ['chess', 'xiangqi'])
        engines.set(game, await load(game));
}

main().catch((error) => {
    console.error(error.message);
    process.exit(1);
});
