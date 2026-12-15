<script lang="ts">
let composerCounter = 0;
</script>

<script setup lang="ts">
// SPDX-FileCopyrightText: 2026 Aloha Social contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import { computed, onMounted, ref } from 'vue';
import { UiApiError } from '../api-error.js';
import { useCapabilities } from '../composables/use-capabilities.js';
import { useComposer } from '../composables/use-composer.js';
import { MAX_CONTENT_WARNING_LENGTH, MAX_POST_LENGTH } from '../core-api.js';
import { useHostBridge } from '../plugin.js';
import type { Attachment, Post, PostVisibility } from '../types.js';

const props = withDefaults(defineProps<{
	inReplyToId?: string | null;
	quotedPostId?: string | null;
	defaultVisibility?: PostVisibility;
	defaultRecipientIds?: string[];
	// Media the host already uploaded (its picker/bridge owns the
	// multipart upload); the composer only carries and can drop them.
	defaultAttachments?: Attachment[];
}>(), {
	inReplyToId: null,
	quotedPostId: null,
	defaultVisibility: 'public',
	defaultRecipientIds: () => [],
	defaultAttachments: () => [],
});

const emit = defineEmits<{ created: [post: Post]; cancelReply: []; cancelQuote: [] }>();

const bridge = useHostBridge();
const capabilities = useCapabilities();
const { submitting, error, submit, resetError } = useComposer();
const fieldId = `aloha-composer-${++composerCounter}`;

const signedIn = ref<boolean | null>(null);
const content = ref('');
const contentWarning = ref('');
const showWarning = ref(false);
const visibility = ref<PostVisibility>(props.defaultVisibility);
const recipients = ref(props.defaultRecipientIds.join(', '));
const attachments = ref<Attachment[]>([...props.defaultAttachments]);
const showPoll = ref(false);
const pollOptions = ref<string[]>(['', '']);
const pollMultiple = ref(false);
const pollHideTotals = ref(false);
const pollExpiresInSeconds = ref(3600);
const pollExpiryOptions = [
	{ value: 300, label: '5 minutes' },
	{ value: 3600, label: '1 hour' },
	{ value: 86400, label: '1 day' },
	{ value: 604800, label: '7 days' },
] as const;
// The core reply rule vocabulary: comma-free single parts plus the two
// states. 'everyone' is the default and is left out of the request.
const replyPolicy = ref<string>('everyone');
const replyPolicyOptions = [
	{ value: 'everyone', label: 'Everyone' },
	{ value: 'followers', label: 'Followers' },
	{ value: 'following', label: 'Accounts I follow' },
	{ value: 'mentioned', label: 'Mentioned accounts' },
	{ value: 'nobody', label: 'Nobody (author only)' },
] as const;
const success = ref(false);

const contentLength = computed(() => Array.from(content.value).length);
const warningLength = computed(() => Array.from(contentWarning.value).length);
const tooLong = computed(() => contentLength.value > MAX_POST_LENGTH);
const warningTooLong = computed(() => warningLength.value > MAX_CONTENT_WARNING_LENGTH);
const parsedRecipientIds = computed(() => [...new Set(
	recipients.value.split(/[\s,;]+/).map((recipientId) => recipientId.trim()).filter((recipientId) => recipientId !== ''),
)]);
// A direct reply inherits the parent conversation's participants in the
// core, so an explicit recipient is only required for a direct root post.
const directRecipientsMissing = computed(() => (
	visibility.value === 'direct'
	&& parsedRecipientIds.value.length === 0
	&& props.inReplyToId === null
));
const parsedPollOptions = computed(() => pollOptions.value.map((option) => option.trim()));
// The core bounds (2..4 options, titles up to 50 characters) mirrored
// here so an incomplete poll blocks submit instead of failing remotely.
const pollInvalid = computed(() => (
	showPoll.value
	&& (
		parsedPollOptions.value.length < 2
		|| parsedPollOptions.value.length > 4
		|| parsedPollOptions.value.some((option) => option === '' || Array.from(option).length > 50)
	)
));

function addPollOption(): void {
	if (pollOptions.value.length < 4) {
		pollOptions.value = [...pollOptions.value, ''];
	}
}

function removeAttachment(attachmentId: string): void {
	attachments.value = attachments.value.filter((attachment) => attachment.id !== attachmentId);
}

function removePollOption(index: number): void {
	if (pollOptions.value.length > 2) {
		pollOptions.value = pollOptions.value.filter((_, optionIndex) => optionIndex !== index);
	}
}
// A loaded manifest is authoritative: when it says posts are off, the form
// is replaced by the reason instead of offering a dead-end submit. An
// unknown manifest (old core, failed fetch) leaves the form as it was.
const postsUnavailable = computed(() => !capabilities.isEnabled('posts'));
const postsUnavailableExplanation = computed(() => {
	switch (capabilities.reason('posts')) {
		case 'disabled':
			return 'It has been disabled by the instance administrator.';
		case 'not_configured':
			return 'It is not configured on this instance.';
		default:
			return 'It is currently unavailable.';
	}
});
const canSubmit = computed(() => (
	signedIn.value === true
	&& !postsUnavailable.value
	&& content.value.trim() !== ''
	&& !tooLong.value
	&& !warningTooLong.value
	&& !directRecipientsMissing.value
	&& !pollInvalid.value
	&& !submitting.value
));
const errorFields = computed(() => (error.value instanceof UiApiError ? error.value.fields : {}));
const signInUrl = computed(() => bridge.loginUrl(currentPath()));

onMounted(async () => {
	try {
		signedIn.value = (await bridge.currentUser()) !== null;
	} catch {
		// A host session lookup failure means the composer cannot know whether
		// a write is allowed; showing the sign-in state is safer than a form
		// that is guaranteed to answer 401.
		signedIn.value = false;
	}
});

async function onSubmit(): Promise<void> {
	success.value = false;
	resetError();

	if (!canSubmit.value) {
		return;
	}

	const post = await submit({
		content: content.value,
		visibility: visibility.value,
		contentWarning: showWarning.value ? contentWarning.value : null,
		inReplyToId: props.inReplyToId,
		replyPolicy: replyPolicy.value === 'everyone' ? null : replyPolicy.value,
		quotedPostId: props.quotedPostId,
		recipientIds: visibility.value === 'direct' ? parsedRecipientIds.value : undefined,
		poll: showPoll.value
			? {
				options: parsedPollOptions.value,
				multiple: pollMultiple.value,
				hideTotals: pollHideTotals.value,
				expiresInSeconds: pollExpiresInSeconds.value,
			}
			: undefined,
		attachmentIds: attachments.value.map((attachment) => attachment.id),
	});

	if (post === null) {
		return;
	}

	content.value = '';
	contentWarning.value = '';
	recipients.value = '';
	attachments.value = [];
	showPoll.value = false;
	pollOptions.value = ['', ''];
	pollMultiple.value = false;
	pollHideTotals.value = false;
	pollExpiresInSeconds.value = 3600;
	showWarning.value = false;
	success.value = true;
	emit('created', post);
}

function currentPath(): string {
	if (typeof window === 'undefined') {
		return '/';
	}

	return window.location.pathname + window.location.search;
}
</script>

<template>
	<section class="aloha-composer" aria-label="Write a post" :aria-busy="submitting">
		<p v-if="signedIn === null" class="aloha-composer__status" role="status" aria-live="polite">
			Checking your session…
		</p>

		<p v-else-if="signedIn === false" class="aloha-composer__status">
			<a :href="signInUrl">Sign in to post</a>
		</p>

		<p v-else-if="postsUnavailable" class="aloha-composer__status" role="status">
			Posting is not available on this instance. {{ postsUnavailableExplanation }}
		</p>

		<form v-else class="aloha-composer__form" @submit.prevent="onSubmit">
			<div v-if="inReplyToId !== null" class="aloha-composer__reply-context">
				<span>Replying to a post</span>
				<button type="button" class="aloha-composer__reply-cancel" @click="emit('cancelReply')">
					Cancel reply
				</button>
			</div>

			<div v-if="quotedPostId !== null" class="aloha-composer__quote-context">
				<span>Quoting a post</span>
				<button type="button" class="aloha-composer__quote-cancel" @click="emit('cancelQuote')">
					Cancel quote
				</button>
			</div>

			<label :for="`${fieldId}-content`" class="aloha-composer__label">{{ inReplyToId !== null ? 'Write a reply' : quotedPostId !== null ? 'Write a quote post' : "What's new?" }}</label>
			<textarea
				:id="`${fieldId}-content`"
				v-model="content"
				class="aloha-composer__content"
				rows="4"
				:aria-invalid="tooLong"
				:aria-describedby="`${fieldId}-count`"
			/>
			<p
				:id="`${fieldId}-count`"
				class="aloha-composer__count"
				:class="{ 'aloha-composer__count--over': tooLong }"
			>
				{{ contentLength }} / {{ MAX_POST_LENGTH }}
			</p>

			<ul v-if="attachments.length > 0" class="aloha-composer__attachments" aria-label="Attached media">
				<li v-for="attachment in attachments" :key="attachment.id" class="aloha-composer__attachment">
					<img
						v-if="attachment.media_type === 'image'"
						:src="attachment.thumbnail_url ?? attachment.url"
						:alt="attachment.alt_text ?? ''"
					/>
					<span v-else class="aloha-composer__attachment-kind">{{ attachment.media_type }}</span>
					<button
						type="button"
						:aria-label="`Remove attachment ${attachment.alt_text ?? attachment.id}`"
						@click="removeAttachment(attachment.id)"
					>
						Remove
					</button>
				</li>
			</ul>

			<label class="aloha-composer__toggle">
				<input v-model="showWarning" type="checkbox" />
				Content warning
			</label>

			<div v-if="showWarning" class="aloha-composer__field">
				<label :for="`${fieldId}-warning`">Content warning</label>
				<input
					:id="`${fieldId}-warning`"
					v-model="contentWarning"
					type="text"
					:aria-invalid="warningTooLong"
				/>
				<p class="aloha-composer__count">{{ warningLength }} / {{ MAX_CONTENT_WARNING_LENGTH }}</p>
			</div>

			<label class="aloha-composer__toggle">
				<input v-model="showPoll" type="checkbox" />
				Add poll
			</label>

			<fieldset v-if="showPoll" class="aloha-composer__poll">
				<legend>Poll</legend>
				<div
					v-for="(option, index) in pollOptions"
					:key="index"
					class="aloha-composer__poll-option"
				>
					<label :for="`${fieldId}-poll-option-${index}`">Option {{ index + 1 }}</label>
					<input
						:id="`${fieldId}-poll-option-${index}`"
						v-model="pollOptions[index]"
						type="text"
						:aria-invalid="option.trim() !== '' && Array.from(option.trim()).length > 50"
					/>
					<button
						v-if="pollOptions.length > 2"
						type="button"
						:aria-label="`Remove poll option ${index + 1}`"
						@click="removePollOption(index)"
					>
						Remove
					</button>
				</div>
				<button
					v-if="pollOptions.length < 4"
					type="button"
					class="aloha-composer__poll-add"
					@click="addPollOption"
				>
					Add option
				</button>

				<label class="aloha-composer__toggle">
					<input v-model="pollMultiple" type="checkbox" />
					Multiple choice
				</label>
				<label class="aloha-composer__toggle">
					<input v-model="pollHideTotals" type="checkbox" />
					Hide totals until the poll ends
				</label>

				<div class="aloha-composer__field">
					<label :for="`${fieldId}-poll-expiry`">Poll ends after</label>
					<select :id="`${fieldId}-poll-expiry`" v-model="pollExpiresInSeconds">
						<option v-for="option in pollExpiryOptions" :key="option.value" :value="option.value">
							{{ option.label }}
						</option>
					</select>
				</div>

				<p v-if="pollInvalid" class="aloha-composer__count">
					A poll needs 2 to 4 options of at most 50 characters.
				</p>
			</fieldset>

			<div class="aloha-composer__field">
				<label :for="`${fieldId}-visibility`">Visibility</label>
				<select :id="`${fieldId}-visibility`" v-model="visibility">
					<option value="public">Public</option>
					<option value="unlisted">Unlisted</option>
					<option value="followers">Followers only</option>
					<option value="direct">Direct</option>
				</select>
			</div>

			<div v-if="visibility === 'direct'" class="aloha-composer__field">
				<label :for="`${fieldId}-recipients`">Recipients</label>
				<input
					:id="`${fieldId}-recipients`"
					v-model="recipients"
					type="text"
					placeholder="bob, carol"
					:aria-invalid="directRecipientsMissing"
					:aria-describedby="`${fieldId}-recipients-hint`"
				/>
				<p :id="`${fieldId}-recipients-hint`" class="aloha-composer__count">
					<template v-if="inReplyToId !== null">
						Leave blank to reply to the conversation participants, or add local account IDs separated by commas.
					</template>
					<template v-else>
						Local account IDs, separated by commas.
					</template>
				</p>
			</div>

			<div class="aloha-composer__field">
				<label :for="`${fieldId}-reply-policy`">Who can reply</label>
				<select :id="`${fieldId}-reply-policy`" v-model="replyPolicy">
					<option v-for="option in replyPolicyOptions" :key="option.value" :value="option.value">
						{{ option.label }}
					</option>
				</select>
			</div>

			<p v-if="error" class="aloha-composer__error" role="alert">
				{{ error.message }}
				<span v-for="(message, field) in errorFields" :key="field" class="aloha-composer__field-error">
					{{ field }}: {{ message }}
				</span>
			</p>

			<p v-if="success" class="aloha-composer__success" role="status" aria-live="polite">
				Posted.
			</p>

			<button class="aloha-composer__submit" type="submit" :disabled="!canSubmit">
				{{ submitting ? 'Posting…' : 'Post' }}
			</button>
		</form>
	</section>
</template>

<style scoped>
.aloha-composer {
	display: grid;
	gap: 0.75rem;
}

.aloha-composer__form {
	display: grid;
	gap: 0.75rem;
	padding: 1rem;
	border: 1px solid var(--aloha-border-color, #d9dee7);
	border-radius: 0.5rem;
}

.aloha-composer__label {
	font-weight: 700;
}

.aloha-composer__reply-context,
.aloha-composer__quote-context {
	display: flex;
	align-items: center;
	gap: 0.5rem;
	color: var(--aloha-muted-text, #5f6b7a);
	font-size: 0.875rem;
}

.aloha-composer__reply-cancel,
.aloha-composer__quote-cancel {
	padding: 0.25rem 0.6rem;
	border: 1px solid var(--aloha-border-color, #d9dee7);
	border-radius: 0.5rem;
	background: var(--aloha-button-background, transparent);
	color: inherit;
	cursor: pointer;
}

.aloha-composer__reply-cancel:focus-visible,
.aloha-composer__quote-cancel:focus-visible {
	outline: 2px solid var(--aloha-focus-color, #2457a6);
	outline-offset: 2px;
}

.aloha-composer__content,
.aloha-composer__field input,
.aloha-composer__field select {
	width: 100%;
	box-sizing: border-box;
	padding: 0.6rem 0.7rem;
	border: 1px solid var(--aloha-border-color, #d9dee7);
	border-radius: 0.5rem;
	font: inherit;
	background: var(--aloha-input-background, transparent);
	color: inherit;
}

.aloha-composer__content {
	resize: vertical;
	min-height: 6rem;
}

.aloha-composer__content[aria-invalid='true'],
.aloha-composer__field input[aria-invalid='true'] {
	border-color: var(--aloha-error-text, #9f1d20);
}

.aloha-composer__count {
	margin: 0;
	color: var(--aloha-muted-text, #5f6b7a);
	font-size: 0.8125rem;
}

.aloha-composer__count--over {
	color: var(--aloha-error-text, #9f1d20);
}

.aloha-composer__toggle {
	display: flex;
	align-items: center;
	gap: 0.5rem;
}

.aloha-composer__field {
	display: grid;
	gap: 0.35rem;
}

.aloha-composer__attachments {
	display: flex;
	flex-wrap: wrap;
	gap: 0.5rem;
	list-style: none;
	margin: 0;
	padding: 0;
}

.aloha-composer__attachment {
	display: flex;
	align-items: center;
	gap: 0.5rem;
	padding: 0.35rem 0.35rem 0.35rem 0.6rem;
	border: 1px solid var(--aloha-border-color, #d9dee7);
	border-radius: 0.5rem;
}

.aloha-composer__attachment img {
	display: block;
	width: 3rem;
	height: 3rem;
	object-fit: cover;
	border-radius: 0.35rem;
}

.aloha-composer__attachment button {
	padding: 0.25rem 0.6rem;
	border: 1px solid var(--aloha-border-color, #d9dee7);
	border-radius: 0.5rem;
	background: var(--aloha-button-background, transparent);
	color: inherit;
	cursor: pointer;
}

.aloha-composer__poll {
	display: grid;
	gap: 0.6rem;
	margin: 0;
	padding: 0.75rem;
	border: 1px solid var(--aloha-border-color, #d9dee7);
	border-radius: 0.5rem;
}

.aloha-composer__poll-option {
	display: grid;
	grid-template-columns: auto 1fr auto;
	align-items: center;
	gap: 0.5rem;
}

.aloha-composer__poll-option input {
	width: 100%;
	box-sizing: border-box;
	padding: 0.6rem 0.7rem;
	border: 1px solid var(--aloha-border-color, #d9dee7);
	border-radius: 0.5rem;
	font: inherit;
	background: var(--aloha-input-background, transparent);
	color: inherit;
}

.aloha-composer__poll legend {
	padding: 0 0.25rem;
	font-weight: 700;
}

.aloha-composer__poll-add {
	justify-self: start;
	padding: 0.35rem 0.7rem;
	border: 1px solid var(--aloha-border-color, #d9dee7);
	border-radius: 0.5rem;
	background: var(--aloha-button-background, transparent);
	color: inherit;
	cursor: pointer;
}

.aloha-composer__error {
	display: grid;
	gap: 0.25rem;
	margin: 0;
	color: var(--aloha-error-text, #9f1d20);
}

.aloha-composer__field-error {
	font-size: 0.875rem;
}

.aloha-composer__success {
	margin: 0;
	color: var(--aloha-success-text, #1f6b45);
}

.aloha-composer__submit {
	justify-self: start;
	padding: 0.55rem 1rem;
	border: 1px solid var(--aloha-border-color, #d9dee7);
	border-radius: 0.5rem;
	background: var(--aloha-button-background, transparent);
	cursor: pointer;
}

.aloha-composer__submit:disabled {
	cursor: not-allowed;
	opacity: 0.6;
}

.aloha-composer__submit:focus-visible,
.aloha-composer__content:focus-visible,
.aloha-composer__field input:focus-visible,
.aloha-composer__field select:focus-visible {
	outline: 2px solid var(--aloha-focus-color, #2457a6);
	outline-offset: 2px;
}

.aloha-composer__status {
	margin: 0;
	color: var(--aloha-muted-text, #5f6b7a);
}
</style>
