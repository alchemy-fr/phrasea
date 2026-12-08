import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';
import {cleanup, render, screen, waitFor} from '@testing-library/react';
import {I18nextProvider} from 'react-i18next';
import {createI18n} from '@/i18n';
import {
    type AudioWaveformData,
    FLAT_PEAKS,
    MAX_DECODED_AUDIO_BYTES,
} from '@alchemy/ui/utils/audioWaveform';
import {AudioPlayer} from './AudioPlayer';

const mocks = vi.hoisted(() => {
    const decodedData = {duration: 60};
    const render = vi.fn(() => Promise.resolve());
    const wavesurfer = {
        on: vi.fn(() => () => undefined),
        getDuration: vi.fn(() => 60),
        setOptions: vi.fn(),
        getDecodedData: vi.fn(() => decodedData),
        getRenderer: () => ({render}),
        play: vi.fn(() => Promise.resolve()),
        pause: vi.fn(),
        isPlaying: () => false,
    };

    return {
        wavesurfer,
        render,
        decodedData,
        options: [] as Record<string, unknown>[],
        decodeAudioPeaks: vi.fn(),
    };
});

vi.mock('@wavesurfer/react', () => ({
    useWavesurfer: (options: Record<string, unknown>) => {
        mocks.options.push(options);

        return {
            wavesurfer: mocks.wavesurfer,
            currentTime: 0,
            isReady: true,
            isPlaying: false,
        };
    },
}));
vi.mock('wavesurfer.js/dist/plugins/timeline.esm.js', () => ({
    default: {create: () => ({})},
}));
vi.mock('wavesurfer.js/dist/plugins/zoom.esm.js', () => ({
    default: {create: () => ({})},
}));
vi.mock('wavesurfer.js/dist/plugins/regions.esm.js', () => ({
    default: {create: () => ({})},
}));
vi.mock('@alchemy/ui/utils/audioWaveform', async importOriginal => ({
    ...(await importOriginal<
        typeof import('@alchemy/ui/utils/audioWaveform')
    >()),
    decodeAudioPeaks: mocks.decodeAudioPeaks,
}));

function renderPlayer(props: Partial<Parameters<typeof AudioPlayer>[0]>) {
    return render(
        <I18nextProvider i18n={createI18n('en')}>
            <AudioPlayer src="http://x/a.mp3" {...props} />
        </I18nextProvider>
    );
}

const unavailable = () => screen.queryByTestId('audio-waveform-unavailable');

describe('AudioPlayer', () => {
    beforeEach(() => {
        mocks.options.length = 0;
        mocks.wavesurfer.setOptions.mockClear();
        mocks.render.mockClear();
        mocks.decodeAudioPeaks.mockReset();
        // Still decoding
        mocks.decodeAudioPeaks.mockReturnValue(new Promise(() => undefined));
    });
    afterEach(cleanup);

    it('is created with flat peaks, so that the sound is streamed', () => {
        renderPlayer({size: 1000});

        expect(mocks.options.length).toBeGreaterThan(0);
        for (const options of mocks.options) {
            expect(options.peaks).toBe(FLAT_PEAKS);
            expect(options.url).toBe('http://x/a.mp3');
        }
    });

    it('draws the waveform decoded in the background', async () => {
        const onPeaks = vi.fn();
        mocks.decodeAudioPeaks.mockResolvedValue({
            duration: 59.9,
            peaks: [0.5, 1],
        });
        renderPlayer({size: MAX_DECODED_AUDIO_BYTES, onPeaks});

        await waitFor(() => expect(onPeaks).toHaveBeenCalledWith([0.5, 1]));
        expect(mocks.decodeAudioPeaks).toHaveBeenCalledWith(
            'http://x/a.mp3',
            expect.any(AbortSignal)
        );
        expect(mocks.wavesurfer.setOptions).toHaveBeenCalledWith({
            peaks: [Float32Array.from([0.5, 1])],
            duration: 60,
        });
        expect(mocks.render).toHaveBeenCalledWith(mocks.decodedData);
        expect(unavailable()).toBeNull();
    });

    it('never downloads a large file, and says the waveform is missing', () => {
        const onPeaks = vi.fn();
        renderPlayer({size: MAX_DECODED_AUDIO_BYTES + 1, onPeaks});

        expect(mocks.decodeAudioPeaks).not.toHaveBeenCalled();
        expect(mocks.wavesurfer.setOptions).not.toHaveBeenCalled();
        expect(onPeaks).not.toHaveBeenCalled();
        expect(unavailable()?.textContent).toBe('Waveform not available');
    });

    it('never downloads a file of unknown size', () => {
        renderPlayer({controls: false});

        expect(mocks.decodeAudioPeaks).not.toHaveBeenCalled();
        expect(unavailable()).toBeTruthy();
    });

    it('says the waveform is missing when it cannot be decoded', async () => {
        mocks.decodeAudioPeaks.mockRejectedValue(new Error('Bad file'));
        renderPlayer({size: 1000});

        await waitFor(() => expect(unavailable()).toBeTruthy());
    });

    it('draws a given waveform without decoding the file', () => {
        const onPeaks = vi.fn();
        const waveform: AudioWaveformData = {duration: 60, peaks: [0.25]};
        renderPlayer({size: MAX_DECODED_AUDIO_BYTES * 10, waveform, onPeaks});

        expect(mocks.decodeAudioPeaks).not.toHaveBeenCalled();
        expect(mocks.wavesurfer.setOptions).toHaveBeenCalledWith({
            peaks: [Float32Array.from([0.25])],
            duration: 60,
        });
        expect(onPeaks).toHaveBeenCalledWith([0.25]);
        expect(unavailable()).toBeNull();
    });

    it('waits for a pending waveform before decoding the file', async () => {
        const onPeaks = vi.fn();
        const {rerender} = renderPlayer({
            size: 1000,
            waveformPending: true,
            onPeaks,
        });

        expect(mocks.decodeAudioPeaks).not.toHaveBeenCalled();
        expect(unavailable()).toBeNull();

        // None could be loaded: the file is decoded
        mocks.decodeAudioPeaks.mockResolvedValue({duration: 60, peaks: [1]});
        rerender(
            <I18nextProvider i18n={createI18n('en')}>
                <AudioPlayer
                    src="http://x/a.mp3"
                    size={1000}
                    waveformPending={false}
                    onPeaks={onPeaks}
                />
            </I18nextProvider>
        );
        await waitFor(() => expect(onPeaks).toHaveBeenCalledWith([1]));
    });

    it('draws a waveform loaded after it is shown', () => {
        const {rerender} = renderPlayer({
            size: MAX_DECODED_AUDIO_BYTES * 10,
            waveformPending: true,
        });
        expect(mocks.wavesurfer.setOptions).not.toHaveBeenCalled();
        expect(unavailable()).toBeNull();

        rerender(
            <I18nextProvider i18n={createI18n('en')}>
                <AudioPlayer
                    src="http://x/a.mp3"
                    size={MAX_DECODED_AUDIO_BYTES * 10}
                    waveform={{duration: 60, peaks: [0.25]}}
                />
            </I18nextProvider>
        );
        expect(mocks.decodeAudioPeaks).not.toHaveBeenCalled();
        expect(mocks.wavesurfer.setOptions).toHaveBeenCalledWith({
            peaks: [Float32Array.from([0.25])],
            duration: 60,
        });
        expect(unavailable()).toBeNull();
    });
});
