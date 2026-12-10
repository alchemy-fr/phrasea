/**
 * Waveform of a sound drawn by the audio players.
 *
 * Without peaks, wavesurfer.js downloads the whole file and decodes it before
 * the player can be used: the players are created with `FLAT_PEAKS` instead
 * (streamed playback, flat waveform), and the real waveform is drawn once
 * known. It is decoded in the browser only for files up to
 * `MAX_DECODED_AUDIO_BYTES`: a long recording would take minutes and hundreds
 * of MB of memory.
 */

/** Largest file, in bytes, downloaded and decoded to draw its waveform */
export const MAX_DECODED_AUDIO_BYTES = 2 * 1024 * 1024;

/**
 * Peaks the players are created with: wavesurfer.js then neither downloads
 * nor decodes the file. Never recreate it: a new value recreates the player.
 */
export const FLAT_PEAKS: number[][] = [[0]];

/** Number of peaks of a decoded waveform */
export const WAVEFORM_PEAK_COUNT = 1000;

/** Sample rate the sound is decoded at: enough for a waveform, light */
const DECODE_SAMPLE_RATE = 8000;

export type AudioWaveformData = {
    /** In seconds */
    duration: number;
    /** Of the first channel, in [-1, 1] */
    peaks: number[];
};

/** Whether a file of `size` bytes may be downloaded to draw its waveform */
export function canDecodeAudio(size?: number | null): boolean {
    return typeof size === 'number' && size <= MAX_DECODED_AUDIO_BYTES;
}

/**
 * The highest absolute sample of each of `count` slices of `data` (fewer when
 * `data` has fewer samples).
 */
export function peaksFromChannel(
    data: ArrayLike<number>,
    count: number
): number[] {
    const length = data.length;
    const slices = Math.max(0, Math.min(count, length));
    const peaks: number[] = new Array(slices);
    for (let i = 0; i < slices; i++) {
        const start = Math.floor((i * length) / slices);
        const end = Math.floor(((i + 1) * length) / slices);
        let max = 0;
        for (let j = start; j < end; j++) {
            const value = Math.abs(data[j]);
            if (value > max) {
                max = value;
            }
        }
        peaks[i] = max;
    }

    return peaks;
}

/** Downloads and decodes the sound at `url` into its waveform */
export async function decodeAudioPeaks(
    url: string,
    signal: AbortSignal,
    count: number = WAVEFORM_PEAK_COUNT
): Promise<AudioWaveformData> {
    const response = await fetch(url, {signal});
    if (!response.ok) {
        throw new Error(`The sound cannot be loaded: HTTP ${response.status}`);
    }
    const data = await response.arrayBuffer();
    signal.throwIfAborted();
    const buffer = await new OfflineAudioContext(
        1,
        1,
        DECODE_SAMPLE_RATE
    ).decodeAudioData(data);
    signal.throwIfAborted();

    return {
        duration: buffer.duration,
        peaks: peaksFromChannel(buffer.getChannelData(0), count),
    };
}
