'use client';

import {useQuery} from '@tanstack/react-query';
import type {AudioWaveformData} from '@alchemy/ui/utils/audioWaveform';
import {FileKind, getFileKind} from '@alchemy/ui/utils/mime';
import type {ApiFile} from '@/types/api';
import {getFileWaveform} from '@/lib/api/misc';

/**
 * The waveform computed for an audio file (GET /files/{id}/waveform), loaded
 * in the background: as the props of the `AudioPlayer` of the file, which is
 * shown without waiting for it.
 *
 * `waveformPending` while it is loaded, so that the player does not decode the
 * file in the meantime. None when the file has no computed waveform (404), or
 * when it cannot be loaded: the player decodes a small file itself.
 */
export function useFileWaveform(
    file: Pick<ApiFile, 'id' | 'type'> | undefined
): {
    waveform: AudioWaveformData | undefined;
    waveformPending: boolean;
} {
    const enabled = !!file && getFileKind(file.type) === FileKind.Audio;
    const {data, isPending} = useQuery({
        queryKey: ['file-waveform', file?.id],
        queryFn: ({signal}) => getFileWaveform(file!.id, signal),
        enabled,
        // Computed once for a file
        staleTime: Infinity,
        retry: 1,
    });

    return {
        waveform: enabled ? (data ?? undefined) : undefined,
        waveformPending: enabled && isPending,
    };
}
