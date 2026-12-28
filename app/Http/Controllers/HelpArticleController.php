<?php

namespace App\Http\Controllers;

use App\Services\Support\HelpArticles;
use Illuminate\Http\Request;
use Illuminate\View\View;

class HelpArticleController extends Controller
{
    public function __construct(private readonly HelpArticles $articles) {}

    public function index(Request $request): View
    {
        $query = mb_substr(trim($request->string('q')->toString()), 0, 100);

        return view('support.help.index', [
            'query' => $query,
            'results' => $this->articles->search($query),
            'categories' => $this->articles->byCategory(),
        ]);
    }

    public function show(string $article): View
    {
        $found = $this->articles->find($article);
        abort_if($found === null, 404);

        $neighbours = $this->articles->neighbours($article);

        return view('support.help.show', [
            'slug' => $article,
            'article' => $found,
            'body' => $this->articles->body($article),
            'categoryTitle' => $this->articles->categoryTitle($found['category']),
            'categories' => $this->articles->byCategory(),
            'previous' => $neighbours['previous'] ? [$neighbours['previous'], $this->articles->find($neighbours['previous'])] : null,
            'next' => $neighbours['next'] ? [$neighbours['next'], $this->articles->find($neighbours['next'])] : null,
        ]);
    }
}
