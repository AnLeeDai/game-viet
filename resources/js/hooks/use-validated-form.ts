import type { UrlMethodPair } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { useForm } from 'react-hook-form';
import type { DefaultValues, FieldPath, FieldValues } from 'react-hook-form';

type SubmissionOptions<T extends FieldValues> = {
    resetOnError?: readonly FieldPath<T>[];
    resetOnSuccess?: readonly FieldPath<T>[];
};

export function useValidatedForm<T extends FieldValues>(
    action: UrlMethodPair,
    defaultValues: DefaultValues<T>,
    { resetOnError = [], resetOnSuccess = [] }: SubmissionOptions<T> = {},
) {
    const form = useForm<T>({ defaultValues, shouldUnregister: true });
    const { handleSubmit, resetField, setError } = form;

    const submit = handleSubmit(
        (data) =>
            new Promise<void>((resolve) => {
                router.visit(action.url, {
                    method: action.method,
                    data,
                    preserveState: true,
                    preserveScroll: 'errors',
                    onError(errors) {
                        resetOnError.forEach((name) => resetField(name));

                        Object.entries(errors).forEach(
                            ([name, error], index) => {
                                const knownField = Object.hasOwn(data, name);
                                const field = knownField
                                    ? (name as FieldPath<T>)
                                    : 'root.server';

                                setError(
                                    field,
                                    {
                                        type: 'server',
                                        message: Array.isArray(error)
                                            ? error[0]
                                            : error,
                                    },
                                    { shouldFocus: knownField && index === 0 },
                                );
                            },
                        );
                    },
                    onSuccess() {
                        resetOnSuccess.forEach((name) => resetField(name));
                    },
                    onHttpException(response) {
                        setError('root.server', {
                            type: 'server',
                            message:
                                response.status === 429
                                    ? 'Bạn đã gửi quá nhiều yêu cầu. Hãy thử lại sau.'
                                    : 'Không thể xử lý yêu cầu. Hãy thử lại.',
                        });

                        return false;
                    },
                    onNetworkError() {
                        setError('root.server', {
                            type: 'network',
                            message: 'Không kết nối được. Hãy thử lại.',
                        });

                        return false;
                    },
                    onFinish: () => resolve(),
                });
            }),
    );

    return {
        form,
        formProps: {
            action: action.url,
            method: 'post',
            noValidate: true,
            onSubmit: submit,
        },
    };
}
