import type { Ref } from 'vue';
import type { Paginated } from '@/types/admin';

// Screen controllers own these refs. Only drafts and confirmation input are editable.
type State<T> = Readonly<Ref<T>>;

export type ThemeForm<Values extends object> = {
    readonly values: Values;
    readonly isDirty: State<boolean>;
    readonly processing: State<boolean>;
    /** Laravel field paths include dotted keys for nested inputs. */
    readonly errors: State<Readonly<Record<string, string | undefined>>>;
    readonly error: State<string | null>;
    submit(): void;
    reset(): void;
};

export type ThemeFilters<Filters extends object> = {
    readonly draft: Filters;
    readonly applied: State<Readonly<Filters>>;
    readonly pending: State<boolean>;
    apply(): void;
    reset(): void;
};

export type ThemePaginator = Pick<
    Paginated<unknown>,
    'links' | 'current_page' | 'last_page'
>;

export type ThemeSelection<Key extends string | number> = {
    readonly selected: State<readonly Key[]>;
    readonly state: State<'none' | 'some' | 'all'>;
    readonly canSelectAll: State<boolean>;
    canSelect(this: void, key: Key): boolean;
    toggle(this: void, key: Key, checked: boolean): void;
    toggleAll(this: void, checked: boolean): void;
};

export type ThemeTable<Row, Key extends string | number = string> = {
    readonly rows: State<readonly Row[]>;
    readonly empty: State<boolean>;
    readonly selection?: ThemeSelection<Key>;
    keyOf(this: void, row: Row): Key;
};

export type ThemeConfirmation<Action extends string = string> = {
    readonly pending: State<{
        readonly action: Action;
        readonly targets: readonly {
            readonly id: string;
            readonly name: string;
        }[];
        readonly warning: string;
    } | null>;
    readonly input?: Ref<string>;
    readonly canConfirm: State<boolean>;
    confirm(): void;
    cancel(): void;
};
