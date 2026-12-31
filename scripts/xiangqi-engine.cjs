const { readFileSync } = require('node:fs');
const { gunzipSync } = require('node:zlib');
const KuihuaFish = require('xiaokuihua-engine-xiangqi/kuihuafish.js');

async function createEngine() {
    const wasmBinary = readFileSync(
        require.resolve('xiaokuihua-engine-xiangqi/kuihuafish.wasm'),
    );
    const evaluationFile = '/xiangqi-c07e94a5c7cb.nnue';
    const network = gunzipSync(
        readFileSync(
            require.resolve('xiaokuihua-engine-xiangqi/xiangqi-net.data'),
        ),
    );
    const engine = await KuihuaFish({ wasmBinary, arguments: [] });
    engine.FS.writeFile(evaluationFile, network);
    engine.postMessage(`setoption name EvalFile value ${evaluationFile}`);
    return engine;
}

async function main() {
    const [position, lines] = process.argv.slice(2);
    const engine = await createEngine();
    engine.addMessageListener((message) => {
        if (message.startsWith('bestmove ')) {
            process.stdout.write(message + '\n', () => process.exit(0));
        } else if (message.startsWith('info ')) {
            process.stdout.write(message + '\n');
        }
    });
    engine.postMessage(`setoption name MultiPV value ${lines}`);
    engine.postMessage(position);
    engine.postMessage('go movetime 550');
}

module.exports = createEngine;
if (require.main === module) {
    main().catch((error) => {
        console.error(error);
        process.exit(1);
    });
}
