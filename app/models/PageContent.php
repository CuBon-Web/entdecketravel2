<?php

namespace App\models;

use Illuminate\Database\Eloquent\Model;
use App\models\language\Language;

class PageContent extends Model
{
    protected $table = "page_contents";
    public function rule()
    {
        
    }
    protected function encodeImage($image)
    {
        if (is_array($image)) {
            return json_encode(array_values(array_filter($image)));
        }
        return $image;
    }

    /**
     * Current front-end language code (same session key as languageName()).
     */
    public static function currentLanguage()
    {
        $code = session()->get('localelang');
        if (!$code) {
            $code = session()->get('locale');
        }
        return $code ?: (app()->getLocale() ?: 'vi');
    }

    public static function isEnglish($code)
    {
        return stripos((string) $code, 'en') === 0;
    }

    /**
     * True when the title has no Vietnamese diacritics (treated as an English title).
     */
    public static function isEnglishTitle($title)
    {
        $title = trim((string) $title);
        if ($title === '') {
            return false;
        }
        return !preg_match('/[àáạảãâầấậẩẫăằắặẳẵèéẹẻẽêềếệểễìíịỉĩòóọỏõôồốộổỗơờớợởỡùúụủũưừứựửữỳýỵỷỹđ]/iu', $title);
    }

    /**
     * Pick one language version out of the rows of a single page (quiz_id).
     * Order: exact code, same base language (en / en-US), vi, any English, first row.
     */
    public static function pickLocalized($rows, $code = null)
    {
        $rows = collect($rows)->values();
        if ($rows->isEmpty()) {
            return null;
        }

        $code = $code ?: self::currentLanguage();
        $base = strtolower(explode('-', str_replace('_', '-', $code))[0]);

        $found = $rows->first(function ($row) use ($code) {
            return $row->language === $code;
        });
        if (!$found) {
            $found = $rows->first(function ($row) use ($base) {
                return strtolower(explode('-', str_replace('_', '-', (string) $row->language))[0]) === $base;
            });
        }
        if (!$found) {
            $found = $rows->first(function ($row) {
                return $row->language === 'vi';
            });
        }
        if (!$found) {
            $found = $rows->first(function ($row) {
                return self::isEnglish($row->language);
            });
        }
        return $found ?: $rows->first();
    }

    /**
     * Active pages, one row per page, in the current language (for menus / footer).
     */
    public static function localizedList($code = null)
    {
        return self::where('status', 1)
            ->orderBy('id', 'ASC')
            ->get()
            ->groupBy('quiz_id')
            ->map(function ($rows) use ($code) {
                return self::pickLocalized($rows, $code);
            })
            ->filter()
            ->values();
    }

    /**
     * Find an active page by its (shared) slug and return the current-language version.
     */
    public static function findLocalizedBySlug($slug, $code = null)
    {
        $first = self::where(['slug' => $slug, 'status' => 1])->orderBy('id', 'ASC')->first();
        if (!$first) {
            return null;
        }
        $rows = self::where(['quiz_id' => $first->quiz_id, 'status' => 1])->get();
        return self::pickLocalized($rows, $code) ?: $first;
    }

    /**
     * Slug from the English title; unique across pages (other quiz_id).
     */
    protected function makeUniqueSlug($title, $quizId, $fallback = '')
    {
        $base = trim(to_slug((string) $title), '-');
        if ($base === '') {
            $base = $fallback !== '' && $fallback !== null ? $fallback : 'page-' . $quizId;
        }
        $slug = $base;
        $i = 2;
        while (self::where('slug', $slug)->where('quiz_id', '<>', $quizId)->exists()) {
            $slug = $base . '-' . $i;
            $i++;
        }
        return $slug;
    }

    /**
     * Slug shared by every language of a page (prefer the English row).
     */
    protected function groupSlug($quizId)
    {
        $rows = self::where('quiz_id', $quizId)
            ->whereNotNull('slug')
            ->where('slug', '<>', '')
            ->get();
        $english = $rows->first(function ($row) {
            return self::isEnglish($row->language);
        });
        $row = $english ?: $rows->first();
        return $row ? $row->slug : '';
    }

    /**
     * Apply the slug to every language of the page and 301 the old URL.
     */
    protected function syncGroupSlug($quizId, $newSlug)
    {
        $oldSlugs = self::where('quiz_id', $quizId)
            ->where('slug', '<>', $newSlug)
            ->whereNotNull('slug')
            ->where('slug', '<>', '')
            ->pluck('slug')
            ->unique();

        self::where('quiz_id', $quizId)->update(['slug' => $newSlug]);

        foreach ($oldSlugs as $old) {
            if (function_exists('recordUrlRedirect')) {
                recordUrlRedirect('/policy/' . $old . '.html', '/policy/' . $newSlug . '.html');
            }
        }
    }

    public function savePageContent($request)
    {
        $quiz_id = $request->quiz_id;
        $language = $request->language;
        $nextId = PageContent::max('id') + 1;
        $query = null;
        if($quiz_id != "" && $language != ""){
            $query = PageContent::where([
                'quiz_id' => $quiz_id,
                'language'=> $language
             ])->first();
            if (!$query) {
                $query = new PageContent();
                $query->quiz_id = $quiz_id;
                $query->language = $language;
            }
            $query->title = $request->title;
            $query->content = $request->content;
            $query->status = $request->status;
            $query->type = $request->type;
            $query->image = $this->encodeImage($request->image);
            $query->description = $request->description;

            // Slug comes from the English title and is shared by all languages.
            // A title counts as English when it has no Vietnamese diacritics, whichever
            // language row is being edited (the CRM list edits the default row).
            $currentSlug = $this->groupSlug($quiz_id);
            $regenerate = self::isEnglishTitle($request->title) || $currentSlug === '';
            if ($regenerate) {
                $slug = $this->makeUniqueSlug($request->title, $quiz_id, $currentSlug);
            } else {
                $slug = $currentSlug;
            }
            $query->slug = $slug;
            $query->save();

            if ($regenerate) {
                $this->syncGroupSlug($quiz_id, $slug);
            }
        }else{
            // New page: the title entered is the English title, so the slug is built from it.
            $slug = $this->makeUniqueSlug($request->title, $nextId);
            $listLanguage = Language::get()->toArray();
            foreach ($listLanguage as $item) {
                $query = new PageContent();
                $query->quiz_id = $nextId;
                $query->language = $item['code'];
                $query->title = $request->title;
                $query->content = $request->content;
                $query->status = $request->status;
                $query->type = $request->type;
                $query->image = $this->encodeImage($request->image);
                $query->slug = $slug;
                $query->description = $request->description;
                $query->save();
            }
        }
        return $query;
        
    }
}
