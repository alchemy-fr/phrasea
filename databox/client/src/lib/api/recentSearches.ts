import {api} from './http';
import {
    EntityName,
    HydraCollection,
    RecentSearch,
    SavedSearchData,
} from '@/types/api';

export async function getRecentSearches(
    limit?: number,
    signal?: AbortSignal
): Promise<RecentSearch[]> {
    const res = await api.get<HydraCollection<RecentSearch>>(
        `/${EntityName.RecentSearch}`,
        {params: {limit}, signal}
    );

    return res.member;
}

/** Records a search run by the user: the same search moves to the top */
export function postRecentSearch(data: SavedSearchData): Promise<RecentSearch> {
    return api.post<RecentSearch>(`/${EntityName.RecentSearch}`, data);
}

export function deleteRecentSearch(id: string): Promise<void> {
    return api.delete(`/${EntityName.RecentSearch}/${id}`);
}

export function clearRecentSearches(): Promise<void> {
    return api.post<void>(`/${EntityName.RecentSearch}/clear`, {});
}
