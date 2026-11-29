<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Offline recommendation evaluation corpus.
 *
 * Every row is a public candidate spec: no private, followers-only or
 * deleted content ever enters this fixture. `age` is the number of seconds
 * before the frozen `now` the post was published; `languages` lists the
 * verified language tags (absent means unknown, exactly like a remote row
 * whose origin never proved a tag).
 *
 * The corpus deliberately clusters one remote domain, one topic and one
 * protocol so the diversity rules have something to spread, and mixes
 * English, German and unknown-language rows so the language filter and the
 * `language:unknown` reason are both exercised.
 *
 * @return array{now: string, viewer: string, interests: list<string>, languages: list<string>, candidates: list<array{id: string, kind: string, author: string, content: string, age: int, languages?: list<string>}>}
 */
return [
	'now' => '2026-11-15T12:00:00Z',
	'viewer' => 'alice',
	'interests' => ['php'],
	'languages' => ['en'],
	'candidates' => [
		['id' => 'local:lp1', 'kind' => 'local', 'author' => 'la1', 'content' => '#php tips for beginners', 'age' => 300, 'languages' => ['en']],
		['id' => 'local:lp2', 'kind' => 'local', 'author' => 'la2', 'content' => '#php closures explained', 'age' => 600, 'languages' => ['en']],
		['id' => 'local:lp3', 'kind' => 'local', 'author' => 'la3', 'content' => '#php performance notes', 'age' => 900, 'languages' => ['en']],
		['id' => 'local:lp4', 'kind' => 'local', 'author' => 'la4', 'content' => '#php testing', 'age' => 1200, 'languages' => ['en']],
		['id' => 'local:lp5', 'kind' => 'local', 'author' => 'la5', 'content' => '#php async', 'age' => 1500, 'languages' => ['en']],
		['id' => 'local:lp6', 'kind' => 'local', 'author' => 'la6', 'content' => '#php security', 'age' => 1800, 'languages' => ['en']],
		['id' => 'local:lg1', 'kind' => 'local', 'author' => 'la1', 'content' => 'my garden journal', 'age' => 400, 'languages' => ['de']],
		['id' => 'local:lg2', 'kind' => 'local', 'author' => 'la2', 'content' => 'tomato seedlings', 'age' => 700, 'languages' => ['de']],
		['id' => 'local:lm1', 'kind' => 'local', 'author' => 'la3', 'content' => 'new album review #music', 'age' => 1000, 'languages' => ['en']],
		['id' => 'local:lm2', 'kind' => 'local', 'author' => 'la4', 'content' => 'synth playlist #music', 'age' => 1100, 'languages' => ['en']],
		['id' => 'local:lc1', 'kind' => 'local', 'author' => 'la5', 'content' => 'sourdough notes', 'age' => 1300, 'languages' => ['de']],
		['id' => 'local:lc2', 'kind' => 'local', 'author' => 'la6', 'content' => 'pasta night #cooking', 'age' => 1400, 'languages' => ['en']],
		['id' => 'remote:ra1', 'kind' => 'remote', 'author' => 'https://alpha.example/users/a1', 'content' => '#php remote thread', 'age' => 500, 'languages' => ['en']],
		['id' => 'remote:ra2', 'kind' => 'remote', 'author' => 'https://alpha.example/users/a2', 'content' => '#php federation notes', 'age' => 800, 'languages' => ['en']],
		['id' => 'remote:ra3', 'kind' => 'remote', 'author' => 'https://alpha.example/users/a3', 'content' => 'garden photography #garden', 'age' => 2000, 'languages' => ['en']],
		['id' => 'remote:ra4', 'kind' => 'remote', 'author' => 'https://alpha.example/users/a4', 'content' => 'undisclosed language post', 'age' => 2100],
		['id' => 'remote:rb1', 'kind' => 'remote', 'author' => 'https://beta.example/users/b1', 'content' => '#php on beta', 'age' => 550, 'languages' => ['en']],
		['id' => 'remote:rb2', 'kind' => 'remote', 'author' => 'https://beta.example/users/b2', 'content' => 'music theory #music', 'age' => 850, 'languages' => ['en']],
		['id' => 'remote:rb3', 'kind' => 'remote', 'author' => 'https://beta.example/users/b3', 'content' => 'local news', 'age' => 1900, 'languages' => ['de']],
		['id' => 'remote:rb4', 'kind' => 'remote', 'author' => 'https://beta.example/users/b4', 'content' => 'travel diary #travel', 'age' => 2200, 'languages' => ['en']],
		['id' => 'remote:rc1', 'kind' => 'remote', 'author' => 'https://gamma.example/users/c1', 'content' => '#php gamma', 'age' => 650, 'languages' => ['en']],
		['id' => 'remote:rc2', 'kind' => 'remote', 'author' => 'https://gamma.example/users/c2', 'content' => 'cooking show #cooking', 'age' => 950, 'languages' => ['en']],
		['id' => 'remote:rc3', 'kind' => 'remote', 'author' => 'https://gamma.example/users/c3', 'content' => 'hiking log', 'age' => 1700, 'languages' => ['de']],
		['id' => 'remote:rc4', 'kind' => 'remote', 'author' => 'https://gamma.example/users/c4', 'content' => 'tech rumour #tech', 'age' => 2300, 'languages' => ['en']],
	],
];
