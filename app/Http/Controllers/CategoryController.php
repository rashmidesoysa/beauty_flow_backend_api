<?php

namespace App\Http\Controllers;

use App\Exceptions\BusinessRuleException;
use App\Http\Concerns\HandlesImageUpload;
use App\Http\Requests\CategoryRequest;
use App\Http\Requests\CategoryUpdateRequest;
use App\Models\Category;
use Illuminate\Support\Facades\DB;

class CategoryController extends Controller
{
    use HandlesImageUpload;

    public function index()
    {
        $categories = Category::with('createdBy:id,name')->withCount('items')->orderBy('name')->get()->map(fn ($c) => [
            'id' => $c->id,
            'name' => $c->name,
            'description' => $c->description,
            'image_url' => $c->image_url,
            'items_count' => $c->items_count,
            'created_by' => $c->created_by,
            'created_by_name' => $c->createdBy?->name,
            'created_at' => $c->created_at,
            'updated_at' => $c->updated_at,
        ]);

        return response()->json(['success' => true, 'data' => $categories]);
    }

    public function store(CategoryRequest $request)
    {
        $category = Category::create([
            'name' => $request->name,
            'description' => $request->description,
            'image_url' => $this->resolveImage($request, 'CategoryImages'),
            'created_by' => $request->user()->id,
        ]);

        return response()->json(['success' => true, 'message' => 'Category created successfully', 'data' => $category], 201);
    }

    public function show($id)
    {
        return response()->json(Category::findOrFail($id));
    }

    public function update(CategoryUpdateRequest $request, $id)
    {
        $category = Category::findOrFail($id);
        $category->update([
            'name' => $request->input('name', $category->name),
            'description' => $request->has('description') ? $request->description : $category->description,
            'image_url' => $this->resolveImage($request, 'CategoryImages', $category->image_url),
            'updated_by' => $request->user()->id,
        ]);

        return response()->json(['success' => true, 'message' => 'Category updated successfully', 'data' => $category]);
    }

    public function destroy($id)
    {
        $category = Category::withCount(['items', 'subCategories'])->findOrFail($id);
        if ($category->items_count > 0 || $category->sub_categories_count > 0) {
            throw new BusinessRuleException('This category still has products or sub-categories. Move or delete them first.', 409);
        }

        DB::transaction(function () use ($category) {
            $category->update(['deleted_by' => auth()->id()]);
            $category->delete();
        });

        return response()->json(['success' => true, 'message' => 'Category deleted successfully']);
    }
}
