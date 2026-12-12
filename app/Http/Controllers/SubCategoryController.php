<?php

namespace App\Http\Controllers;

use App\Exceptions\BusinessRuleException;
use App\Http\Concerns\HandlesImageUpload;
use App\Http\Requests\SubCategoryRequest;
use App\Models\SubCategory;
use Illuminate\Support\Facades\DB;

class SubCategoryController extends Controller
{
    use HandlesImageUpload;

    public function index()
    {
        $subCategories = SubCategory::with(['createdBy:id,name', 'category:id,name'])->orderBy('name')->get()->map(fn ($sub) => [
            'id' => $sub->id,
            'category_id' => $sub->category_id,
            'name' => $sub->name,
            'description' => $sub->description,
            'image_url' => $sub->image_url,
            'created_by' => $sub->created_by,
            'created_by_name' => $sub->createdBy?->name,
            'created_at' => $sub->created_at,
            'updated_at' => $sub->updated_at,
            'category' => $sub->category ? ['id' => $sub->category->id, 'name' => $sub->category->name] : null,
        ]);

        return response()->json(['success' => true, 'data' => $subCategories]);
    }

    public function store(SubCategoryRequest $request)
    {
        $subCategory = SubCategory::create([
            'name' => $request->name,
            'description' => $request->description,
            'image_url' => $this->resolveImage($request, 'SubCategoryImages'),
            'category_id' => $request->category_id,
            'created_by' => $request->user()->id,
        ]);

        return response()->json(['success' => true, 'message' => 'Sub-category created successfully', 'data' => $subCategory], 201);
    }

    public function show($id)
    {
        return response()->json(SubCategory::findOrFail($id));
    }

    public function update(SubCategoryRequest $request, $id)
    {
        $subCategory = SubCategory::findOrFail($id);
        $subCategory->update([
            'name' => $request->name,
            'description' => $request->description,
            'image_url' => $this->resolveImage($request, 'SubCategoryImages', $subCategory->image_url),
            'category_id' => $request->category_id,
            'updated_by' => $request->user()->id,
        ]);

        return response()->json(['success' => true, 'message' => 'Sub-category updated successfully', 'data' => $subCategory]);
    }

    public function destroy($id)
    {
        $subCategory = SubCategory::withCount('items')->findOrFail($id);
        if ($subCategory->items_count > 0) {
            throw new BusinessRuleException('This sub-category still has products. Move or delete them first.', 409);
        }

        DB::transaction(function () use ($subCategory) {
            $subCategory->update(['deleted_by' => auth()->id()]);
            $subCategory->delete();
        });

        return response()->json(['success' => true, 'message' => 'Sub-category deleted successfully']);
    }
}
