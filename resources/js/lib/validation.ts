export const emailRules = {
    required: 'Nhập địa chỉ email.',
    maxLength: {
        value: 255,
        message: 'Địa chỉ email tối đa 255 ký tự.',
    },
    pattern: {
        value: /^[^\s@]+@[^\s@]+\.[^\s@]+$/,
        message: 'Nhập địa chỉ email hợp lệ.',
    },
};

export const displayNameRules = {
    required: 'Nhập tên hiển thị.',
    maxLength: {
        value: 255,
        message: 'Tên hiển thị tối đa 255 ký tự.',
    },
    setValueAs: (value: string) => value.trim(),
};
