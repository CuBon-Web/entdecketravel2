<?php

namespace App\Http\Controllers\Client;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\models\PageContent;
use Session;

class PageContentController extends Controller
{
    public function detail($slug)
    {
        // Slug is shared by all languages; show the version for the current language.
    	$data['pagecontentdetail'] = PageContent::findLocalizedBySlug($slug);
        if (!$data['pagecontentdetail']) {
            abort(404);
        }
    	return view('pageContent',$data);
    }
}
