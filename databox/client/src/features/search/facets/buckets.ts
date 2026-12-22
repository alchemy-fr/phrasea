import type {FacetBucket, LabelledBucketValue} from '@/types/api';
import type {ScalarValue} from '../aql/types';

/** Bucket key as `{label, value}`: entities are labelled by the API, scalars are not */
export function resolveBucket(bucket: FacetBucket): LabelledBucketValue {
    const key = bucket.key;
    if (key && typeof key === 'object' && 'value' in key) {
        return key;
    }

    return {
        label: String(key),
        value: key as ScalarValue as LabelledBucketValue['value'],
    };
}

const PATH_SEPARATOR = ' / ';

/** The own name of a collection, whose label is its full path */
export function collectionName(bucket: FacetBucket): string | undefined {
    const name = resolveBucket(bucket).item?.name;

    return typeof name === 'string' ? name : undefined;
}

/** The labels of the parents of a collection, or of an entity found by its label */
export function bucketPath(bucket: FacetBucket): string | undefined {
    const {label, item} = resolveBucket(bucket);
    if (Array.isArray(item?.path)) {
        return item.path.join(PATH_SEPARATOR) || undefined;
    }

    const suffix = PATH_SEPARATOR + collectionName(bucket);

    return label.endsWith(suffix) ? label.slice(0, -suffix.length) : undefined;
}
